<?php
session_start();
require_once "includes/db.php";
require_once "includes/csrf.php";
require_once "includes/functions.php";

// Only logged-in people can book
if (!isset($_SESSION["user_id"])) {
    header("Location: login.php");
    exit;
}

$max_seats = 4;    // the most seats one booking may have

// ---------- 1. Free seats held by bookings nobody paid for in 10 minutes ----------
// ---------- 1. Free seats held by bookings nobody paid for in 10 minutes ----------
release_expired_holds($conn);

// ---------- 2. Find the trip ----------
$trip_id = 0;
if (isset($_GET["trip_id"])) {
    $trip_id = (int) $_GET["trip_id"];
}

$stmt = $conn->prepare(
    "SELECT t.trip_id, t.bus_id, t.departure_time, t.arrival_time, t.fare,
            r.origin, r.destination, b.bus_type, b.plate_number
     FROM trips t
     JOIN routes r ON r.route_id = t.route_id
     JOIN buses  b ON b.bus_id   = t.bus_id
     WHERE t.trip_id = ? AND t.departure_time > NOW() AND t.status = 'scheduled'"
);
$stmt->bind_param("i", $trip_id);
$stmt->execute();
$trip = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$trip) {
    $page_title = "Trip not found";
    require "includes/header.php";
    echo '<div class="card">This trip does not exist or has already left. ';
    echo '<a href="search.php">Search again</a></div>';
    require "includes/footer.php";
    exit;
}

// ---------- 3. Get all the seats of this bus ----------
$stmt = $conn->prepare(
    "SELECT seat_id, seat_number FROM seats
     WHERE bus_id = ? ORDER BY CAST(seat_number AS UNSIGNED)"
);
$stmt->bind_param("i", $trip["bus_id"]);
$stmt->execute();
$seats = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$all_seat_ids = [];
foreach ($seats as $seat) {
    $all_seat_ids[] = $seat["seat_id"];
}

// ---------- 4. The passenger pressed "Continue" ----------
$error = "";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    csrf_check();

    $chosen = [];
    if (isset($_POST["seats"])) {
        $chosen = $_POST["seats"];
    }

    // Make the list safe: whole numbers only, and only seats that belong to this bus
    $seat_ids = [];
    foreach ($chosen as $id) {
        $id = (int) $id;
        if (in_array($id, $all_seat_ids)) {
            $seat_ids[] = $id;
        }
    }

    if (count($seat_ids) == 0) {
        $error = "Please choose at least one seat.";
    } elseif (count($seat_ids) > $max_seats) {
        $error = "You can book at most $max_seats seats at a time.";
    } else {
        $total     = count($seat_ids) * $trip["fare"];
        $reference = "BK" . strtoupper(bin2hex(random_bytes(4)));   // e.g. BK9F3A21C7
        $user_id   = $_SESSION["user_id"];

        // A transaction: either EVERYTHING below is saved, or NOTHING is
        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare(
                "INSERT INTO bookings (reference, user_id, trip_id, total_amount)
                 VALUES (?, ?, ?, ?)"
            );
            $stmt->bind_param("siid", $reference, $user_id, $trip_id, $total);
            $stmt->execute();
            $booking_id = $conn->insert_id;     // the id MySQL just gave the booking
            $stmt->close();

            $stmt = $conn->prepare(
                "INSERT INTO booking_seats (booking_id, seat_id, trip_id) VALUES (?, ?, ?)"
            );
            foreach ($seat_ids as $seat_id) {
                $stmt->bind_param("iii", $booking_id, $seat_id, $trip_id);
                $stmt->execute();
            }
            $stmt->close();

            $conn->commit();

            header("Location: payment.php?booking_id=" . $booking_id);
            exit;

        } catch (mysqli_sql_exception $e) {
            $conn->rollback();      // undo the booking row too

            if ($e->getCode() == 1062) {
                // 1062 = "duplicate": the UNIQUE (trip_id, seat_id) rule refused it
                $error = "Sorry, one of those seats was just taken by someone else. Please choose again.";
            } else {
                $error = "Something went wrong. Please try again.";
            }
        }
    }
}

// ---------- 5. Which seats are taken right now? ----------
$stmt = $conn->prepare("SELECT seat_id FROM booking_seats WHERE trip_id = ?");
$stmt->bind_param("i", $trip_id);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$taken_ids = [];
foreach ($rows as $row) {
    $taken_ids[] = $row["seat_id"];
}

$page_title = "Choose your seats";
$page_script = "seats.js";
require "includes/header.php";
?>

<p><a href="javascript:history.back()">&larr; Back to results</a></p>
<h1>Choose your seats</h1>

<div class="card">
    <strong><?php echo htmlspecialchars($trip["origin"]); ?> to <?php echo htmlspecialchars($trip["destination"]); ?></strong><br>
    <?php echo date("D j M Y, H:i", strtotime($trip["departure_time"])); ?> &middot;
    <?php echo htmlspecialchars($trip["bus_type"]); ?> bus (<?php echo htmlspecialchars($trip["plate_number"]); ?>) &middot;
    GHS <?php echo number_format($trip["fare"], 2); ?> per seat
</div>

<?php if ($error != "") { ?>
    <div class="alert alert-error"><?php echo htmlspecialchars($error); ?></div>
<?php } ?>

<form method="post" class="card" id="seat-form"
      data-fare="<?php echo $trip["fare"]; ?>"
      data-max="<?php echo $max_seats; ?>">
          <?php echo csrf_field(); ?>
    <p>Choose up to <?php echo $max_seats; ?> seats.</p>

    <div class="legend">
        <span>White = available</span>
        <span>Blue = your choice</span>
        <span>Grey, crossed out = taken</span>
    </div>

    <div class="bus-map">
        <?php
        $i = 0;
        foreach ($seats as $seat) {
            $is_taken = in_array($seat["seat_id"], $taken_ids);
        ?>
            <label class="seat <?php if ($is_taken) { echo "taken"; } ?>">
                <input type="checkbox" name="seats[]"
                       value="<?php echo $seat["seat_id"]; ?>"
                       <?php if ($is_taken) { echo "disabled"; } ?>>
                <span><?php echo htmlspecialchars($seat["seat_number"]); ?></span>
            </label>
        <?php
            // After every 2nd seat in a row, leave a gap for the aisle
            if ($i % 4 == 1) {
                echo '<div></div>';
            }
            $i++;
        }
        ?>
    </div>

        <div class="seat-summary">
        <p class="option">Selected seats: <strong class="option" id="chosen-seats">none</strong></p>
        <p class="option">Total: <strong class="option" id="total">GHS 0.00</strong></p>
        <p id="seat-message" class="seat-message"></p>
    </div>

    <button type="submit" class="btn" id="continue-btn">Continue to payment</button>
</form>

<?php require_once "includes/footer.php"; ?>