<?php
session_start();
require_once "includes/db.php";
require_once "includes/csrf.php";

if (!isset($_SESSION["user_id"])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION["user_id"];

// The cancellation policy. CHANGE THIS to match your Requirements document.
$refund_percent = 80;

// ---------- 1. The passenger pressed "Cancel booking" ----------
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST["cancel_booking"])) {
    csrf_check();

    $cancel_id = (int) $_POST["cancel_booking"];

    // The booking must be THEIRS, paid for, and the bus must not have left yet
    $stmt = $conn->prepare(
        "SELECT b.total_amount
         FROM bookings b
         JOIN trips t ON t.trip_id = b.trip_id
         WHERE b.booking_id = ? AND b.user_id = ?
           AND b.status = 'confirmed' AND t.departure_time > NOW()"
    );
    $stmt->bind_param("ii", $cancel_id, $user_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($row) {
        $refund        = round($row["total_amount"] * $refund_percent / 100, 2);
        $method        = "Refund";
        $status        = "refunded";
        $refund_ref    = "REF" . strtoupper(bin2hex(random_bytes(5)));

        $conn->begin_transaction();

        // Free the seats so other people can book them
        $stmt = $conn->prepare("DELETE FROM booking_seats WHERE booking_id = ?");
        $stmt->bind_param("i", $cancel_id);
        $stmt->execute();
        $stmt->close();

        // Mark the booking cancelled
        $stmt = $conn->prepare("UPDATE bookings SET status = 'cancelled' WHERE booking_id = ?");
        $stmt->bind_param("i", $cancel_id);
        $stmt->execute();
        $stmt->close();

        // Record the refund as its own payment row
        $stmt = $conn->prepare(
            "INSERT INTO payments (booking_id, amount, method, status, transaction_ref)
             VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->bind_param("idsss", $cancel_id, $refund, $method, $status, $refund_ref);
        $stmt->execute();
        $stmt->close();

        $conn->commit();

        $_SESSION["flash_success"] = "Booking cancelled. GHS " . number_format($refund, 2) . " will be refunded.";
    } else {
        $_SESSION["flash_error"] = "That booking cannot be cancelled.";
    }

    // Redirect so that refreshing the page does not cancel again
    header("Location: my_bookings.php");
    exit;
}

// ---------- 2. Which tab is open? ----------
$filter = "all";
if (isset($_GET["filter"]) && in_array($_GET["filter"], ["upcoming", "completed", "cancelled"])) {
    $filter = $_GET["filter"];
}

// ---------- 3. Get this user's bookings ----------
$stmt = $conn->prepare(
    "SELECT b.booking_id, b.reference, b.status, b.total_amount,
            t.departure_time, r.origin, r.destination,
            (SELECT p.amount FROM payments p
            WHERE p.booking_id = b.booking_id AND p.status = 'refunded'
            ORDER BY p.payment_id DESC LIMIT 1) AS refund_amount,
            GROUP_CONCAT(s.seat_number ORDER BY CAST(s.seat_number AS UNSIGNED) SEPARATOR ', ') AS seats
     FROM bookings b
     JOIN trips  t ON t.trip_id  = b.trip_id
     JOIN routes r ON r.route_id = t.route_id
     LEFT JOIN booking_seats bs ON bs.booking_id = b.booking_id
     LEFT JOIN seats s          ON s.seat_id     = bs.seat_id
     WHERE b.user_id = ? AND b.status IN ('confirmed', 'completed', 'cancelled')
     GROUP BY b.booking_id, b.reference, b.status, b.total_amount,
              t.departure_time, r.origin, r.destination
     ORDER BY t.departure_time DESC"
);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$all_bookings = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Work out the status to show, and keep only the bookings for the open tab
$bookings = [];
foreach ($all_bookings as $b) {
    if ($b["status"] == "cancelled") {
        $b["label"] = "Cancelled";
    } elseif (strtotime($b["departure_time"]) < time()) {
        $b["label"] = "Completed";
    } else {
        $b["label"] = "Confirmed";
    }

    $keep = false;
    if ($filter == "all") {
        $keep = true;
    } elseif ($filter == "upcoming" && $b["label"] == "Confirmed") {
        $keep = true;
    } elseif ($filter == "completed" && $b["label"] == "Completed") {
        $keep = true;
    } elseif ($filter == "cancelled" && $b["label"] == "Cancelled") {
        $keep = true;
    }

    if ($keep) {
        $bookings[] = $b;
    }
}

// One-time messages (shown once, then removed)
$flash_success = "";
$flash_error   = "";
if (isset($_SESSION["flash_success"])) {
    $flash_success = $_SESSION["flash_success"];
    unset($_SESSION["flash_success"]);
}
if (isset($_SESSION["flash_error"])) {
    $flash_error = $_SESSION["flash_error"];
    unset($_SESSION["flash_error"]);
}

$page_title = "My bookings";
require "includes/header.php";
?>

<h1>My bookings</h1>

<?php if ($flash_success != "") { ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($flash_success); ?></div>
<?php } ?>
<?php if ($flash_error != "") { ?>
    <div class="alert alert-error"><?php echo htmlspecialchars($flash_error); ?></div>
<?php } ?>

<div class="tabs">
    <a class="tab <?php if ($filter == "all") { echo "active"; } ?>" href="my_bookings.php">All</a>
    <a class="tab <?php if ($filter == "upcoming") { echo "active"; } ?>" href="my_bookings.php?filter=upcoming">Upcoming</a>
    <a class="tab <?php if ($filter == "completed") { echo "active"; } ?>" href="my_bookings.php?filter=completed">Completed</a>
    <a class="tab <?php if ($filter == "cancelled") { echo "active"; } ?>" href="my_bookings.php?filter=cancelled">Cancelled</a>
</div>

<?php if (count($bookings) == 0) { ?>
    <div class="card">No bookings here yet. <a href="search.php">Search for a bus</a></div>
<?php } else { ?>
    <div class="table-wrap">
    <table class="table">
        <tr>
            <th>Reference</th>
            <th>Route</th>
            <th>Travel date</th>
            <th>Seats</th>
            <th>Total</th>
            <th>Status</th>
            <th>Actions</th>
        </tr>
        <?php foreach ($bookings as $b) { ?>
            <tr>
                <td><?php echo htmlspecialchars($b["reference"]); ?></td>
                <td><?php echo htmlspecialchars($b["origin"]); ?> to <?php echo htmlspecialchars($b["destination"]); ?></td>
                <td><?php echo date("D j M Y, H:i", strtotime($b["departure_time"])); ?></td>
                <td><?php echo $b["seats"] != "" ? htmlspecialchars($b["seats"]) : "-"; ?></td>
                <td>GHS <?php echo number_format($b["total_amount"], 2); ?></td>
                <td><span class="badge badge-<?php echo strtolower($b["label"]); ?>"><?php echo $b["label"]; ?></span>                    <?php if ($b["label"] == "Cancelled" && $b["refund_amount"] !== null) { ?>
                        <br><small>Refunded: GHS <?php echo number_format($b["refund_amount"], 2); ?></small>
                    <?php } ?></td>

                <td>
                    <div class="actions">
                        <?php if ($b["label"] != "Cancelled") { ?>
                            <a class="btn btn-secondary btn-small" href="ticket.php?booking_id=<?php echo $b["booking_id"]; ?>">View ticket</a>
                        <?php } ?>

                        <?php if ($b["label"] == "Confirmed") { ?>
                            <form method="post"
                                  onsubmit="return confirm('Cancel this booking? You will get <?php echo $refund_percent; ?>% of the fare back.');">
                                <button type="submit" name="cancel_booking" value="<?php echo $b["booking_id"]; ?>"
                                        class="btn btn-danger btn-small">Cancel</button>
                                            <?php echo csrf_field(); ?>
                            </form>
                        <?php } ?>
                    </div>
                </td>
            </tr>
        <?php } ?>
    </table>
    </div>
<?php } ?>

<?php require_once "includes/footer.php"; ?>