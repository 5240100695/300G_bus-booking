<?php
session_start();
require "includes/db.php";
require "includes/csrf.php";
require_once "includes/mail.php";

// Only logged-in people can pay
if (!isset($_SESSION["user_id"])) {
    header("Location: login.php");
    exit;
}

$user_id    = $_SESSION["user_id"];
$booking_id = 0;
if (isset($_GET["booking_id"])) {
    $booking_id = (int) $_GET["booking_id"];
}

// ---------- 1. Find the booking ----------
// It must belong to THIS user, still be pending, and be less than 10 minutes old.
$stmt = $conn->prepare(
    "SELECT b.booking_id, b.reference, b.total_amount,
            TIMESTAMPDIFF(SECOND, NOW(), b.created_at + INTERVAL 10 MINUTE) AS seconds_left,
            t.departure_time, r.origin, r.destination,
            bu.bus_type, bu.plate_number
     FROM bookings b
     JOIN trips  t  ON t.trip_id  = b.trip_id
     JOIN routes r  ON r.route_id = t.route_id
     JOIN buses  bu ON bu.bus_id  = t.bus_id
     WHERE b.booking_id = ? AND b.user_id = ? AND b.status = 'pending'
       AND b.created_at > (NOW() - INTERVAL 10 MINUTE)"
);
$stmt->bind_param("ii", $booking_id, $user_id);
$stmt->execute();
$booking = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$booking) {
    $page_title = "Booking not found";
    require "includes/header.php";
    echo '<div class="card">This booking does not exist, has expired, or was already paid. ';
    echo '<a href="search.php">Search for a bus</a></div>';
    require "includes/footer.php";
    exit;
}

// ---------- 2. The seats of this booking ----------
$stmt = $conn->prepare(
    "SELECT bs.seat_id, s.seat_number
     FROM booking_seats bs
     JOIN seats s ON s.seat_id = bs.seat_id
     WHERE bs.booking_id = ?
     ORDER BY CAST(s.seat_number AS UNSIGNED)"
);
$stmt->bind_param("i", $booking_id);
$stmt->execute();
$seats = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$errors = [];
$names  = [];
$ages   = [];
$method = "Mobile money";

// Every form on this page must carry the secret token
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    csrf_check();
}

// ---------- 3a. The passenger pressed "Cancel" ----------
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST["cancel"])) {

    $conn->begin_transaction();

    $stmt = $conn->prepare("DELETE FROM booking_seats WHERE booking_id = ?");
    $stmt->bind_param("i", $booking_id);
    $stmt->execute();
    $stmt->close();

    $stmt = $conn->prepare(
        "UPDATE bookings SET status = 'cancelled' WHERE booking_id = ? AND user_id = ?"
    );
    $stmt->bind_param("ii", $booking_id, $user_id);
    $stmt->execute();
    $stmt->close();

    $conn->commit();

    header("Location: search.php");
    exit;
}

// ---------- 3b. The passenger pressed "Pay" ----------
if ($_SERVER["REQUEST_METHOD"] == "POST" && !isset($_POST["cancel"])) {

    // Read and check the passenger details for every seat
    foreach ($seats as $seat) {
        $id   = $seat["seat_id"];
        $name = "";
        $age  = 0;
        if (isset($_POST["name"][$id])) {
            $name = trim($_POST["name"][$id]);
        }
        if (isset($_POST["age"][$id])) {
            $age = (int) $_POST["age"][$id];
        }
        $names[$id] = $name;
        $ages[$id]  = $age;

        if ($name == "") {
            $errors[] = "Please enter the passenger name for seat " . $seat["seat_number"] . ".";
        }
        if ($age < 1 || $age > 150) {
            $errors[] = "Please enter a valid age for seat " . $seat["seat_number"] . ".";
        }
    }

    // Check the payment method
    if (isset($_POST["method"])) {
        $method = $_POST["method"];
    }
    if (!in_array($method, ["Mobile money", "Card"])) {
        $errors[] = "Please choose a payment method.";
        $method = "Mobile money";
    }

    // TEST MODE ONLY: do we pretend the payment worked or failed?
    $test_result = "success";
    if (isset($_POST["test_result"]) && $_POST["test_result"] == "fail") {
        $test_result = "fail";
    }

    // Everything is valid: "take the payment"
    if (empty($errors)) {
        $amount          = (float) $booking["total_amount"];
        $transaction_ref = "TEST" . strtoupper(bin2hex(random_bytes(5)));

        if ($test_result == "fail") {
            // Record the failed attempt. The booking stays pending so they can try again.
            $status = "failed";
            $stmt = $conn->prepare(
                "INSERT INTO payments (booking_id, amount, method, status, transaction_ref)
                 VALUES (?, ?, ?, ?, ?)"
            );
            $stmt->bind_param("idsss", $booking_id, $amount, $method, $status, $transaction_ref);
            $stmt->execute();
            $stmt->close();

            $errors[] = "The payment failed. Your seats are still held. Please try again.";

        } else {
            // Success: save everything together, or nothing
            $conn->begin_transaction();

            // Passenger names and ages
            $stmt = $conn->prepare(
                "UPDATE booking_seats SET passenger_name = ?, passenger_age = ?
                 WHERE booking_id = ? AND seat_id = ?"
            );
            foreach ($seats as $seat) {
                $id = $seat["seat_id"];
                $stmt->bind_param("siii", $names[$id], $ages[$id], $booking_id, $id);
                $stmt->execute();
            }
            $stmt->close();

            // The successful payment
            $status = "successful";
            $stmt = $conn->prepare(
                "INSERT INTO payments (booking_id, amount, method, status, transaction_ref)
                 VALUES (?, ?, ?, ?, ?)"
            );
            $stmt->bind_param("idsss", $booking_id, $amount, $method, $status, $transaction_ref);
            $stmt->execute();
            $stmt->close();

            // The booking is now confirmed
            $stmt = $conn->prepare("UPDATE bookings SET status = 'confirmed' WHERE booking_id = ?");
            $stmt->bind_param("i", $booking_id);
            $stmt->execute();
            $stmt->close();

            // Issue the e-ticket
            $stmt = $conn->prepare("INSERT INTO tickets (booking_id) VALUES (?)");
            $stmt->bind_param("i", $booking_id);
            $stmt->execute();
            $stmt->close();

            $conn->commit();
                        // Send the confirmation email. This comes AFTER the commit, so even if the
            // email fails, the payment and the booking are already safely saved.
            $stmt = $conn->prepare("SELECT full_name, email FROM users WHERE user_id = ?");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $passenger = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            $seat_lines = [];
            foreach ($seats as $seat) {
                $id = $seat["seat_id"];
                $seat_lines[] = "Seat " . $seat["seat_number"] . ": " . $names[$id];
            }

            $body = "Hello " . $passenger["full_name"] . ",\n\n"
                  . "Your seat booking is confirmed.\n\n"
                  . "Reference: " . $booking["reference"] . "\n"
                  . "Route: " . $booking["origin"] . " to " . $booking["destination"] . "\n"
                  . "Departure: " . date("D j M Y, H:i", strtotime($booking["departure_time"])) . "\n"
                  . "Bus: " . $booking["bus_type"] . " (" . $booking["plate_number"] . ")\n"
                  . implode("\n", $seat_lines) . "\n"
                  . "Total paid: GHC " . number_format($amount, 2) . "\n\n"
                  . "View your ticket: http://localhost/bus-booking/ticket.php?booking_id=" . $booking_id . "\n\n"
                  . "Thank you for travelling with Akwaaba Transport Services.";

            send_mail(
                $passenger["email"],
                $passenger["full_name"],
                "Booking confirmed: " . $booking["reference"],
                $body
            );
            header("Location: ticket.php?booking_id=" . $booking_id . "&new=1");
            exit;
        }
    }
}

$minutes_left = max(1, (int) ceil($booking["seconds_left"] / 60));

$page_title = "Passenger details and payment";
require "includes/header.php";
?>

<h1>Passenger details and payment</h1>

<div class="card">
    <strong><?php echo htmlspecialchars($booking["origin"]); ?> to <?php echo htmlspecialchars($booking["destination"]); ?></strong><br>
    <?php echo date("D j M Y, H:i", strtotime($booking["departure_time"])); ?> &middot;
    <?php echo htmlspecialchars($booking["bus_type"]); ?> bus (<?php echo htmlspecialchars($booking["plate_number"]); ?>)<br>
    Seats:
    <?php
    $seat_numbers = [];
    foreach ($seats as $seat) {
        $seat_numbers[] = $seat["seat_number"];
    }
    echo htmlspecialchars(implode(", ", $seat_numbers));
    ?><br>
    <strong>Total: GHS <?php echo number_format($booking["total_amount"], 2); ?></strong><br>
    <small>Your seats are held for about <?php echo $minutes_left; ?> more minute(s).</small>
</div>

<?php if (!empty($errors)) { ?>
    <div class="alert alert-error">
        <?php foreach ($errors as $error) { ?>
            <div><?php echo htmlspecialchars($error); ?></div>
        <?php } ?>
    </div>
<?php } ?>

<form method="post" class="card">
    <?php echo csrf_field(); ?>

    <?php foreach ($seats as $seat) {
        $id = $seat["seat_id"];
    ?>
        <h2>Passenger for seat <?php echo htmlspecialchars($seat["seat_number"]); ?></h2>
        <div class="form-row" style="margin-bottom: 20px;">
            <div class="form-group" style="flex: 3 1 220px;">
                <label for="name<?php echo $id; ?>">Full name</label>
                <input class="option" type="text" id="name<?php echo $id; ?>" name="name[<?php echo $id; ?>]"
                       value="<?php if (isset($names[$id])) { echo htmlspecialchars($names[$id]); } ?>">
            </div>
            <div class="form-group" style="flex: 1 1 100px;">
                <label for="age<?php echo $id; ?>">Age</label>
                <input class="option" type="number" id="age<?php echo $id; ?>" name="age[<?php echo $id; ?>]"
                       min="1" max="120"
                       value="<?php if (isset($ages[$id]) && $ages[$id] > 0) { echo $ages[$id]; } ?>">
            </div>
        </div>
    <?php } ?>

    <h2>Payment method</h2>
    <div class="form-group">
        <label><input type="radio" name="method" value="Mobile money"
            <?php if ($method == "Mobile money") { echo "checked"; } ?>> Mobile money</label>
        <label><input class="option" type="radio" name="method" value="Card"
            <?php if ($method == "Card") { echo "checked"; } ?>> Debit or credit card</label>
    </div>

    <div class="form-group">
        <label for="test_result">Test mode only: pretend the payment...</label>
        <select class="option" id="test_result" name="test_result">
            <option class="option" value="success">succeeds</option>
            <option class="option" value="fail">fails</option>
        </select>
    </div>

    <button type="submit" class="btn">Pay GHS <?php echo number_format($booking["total_amount"], 2); ?></button>
</form>

<form method="post">
    <?php echo csrf_field(); ?>
    <button type="submit" name="cancel" value="1" class="btn btn-secondary">Cancel and release seats</button>
</form>

<?php require "includes/footer.php"; ?>