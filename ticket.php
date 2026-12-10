<?php
session_start();
require "includes/db.php";

if (!isset($_SESSION["user_id"])) {
    header("Location: login.php");
    exit;
}

$user_id    = $_SESSION["user_id"];
$booking_id = 0;
if (isset($_GET["booking_id"])) {
    $booking_id = (int) $_GET["booking_id"];
}

// The booking must belong to this user and be paid for (confirmed or completed)
$stmt = $conn->prepare(
    "SELECT b.booking_id, b.reference, b.status, b.total_amount,
            t.departure_time, t.arrival_time,
            r.origin, r.destination,
            bu.bus_type, bu.plate_number, op.full_name AS operator_name,
            tk.issued_at,
            p.method, p.transaction_ref
     FROM bookings b
     JOIN trips   t  ON t.trip_id     = b.trip_id
     JOIN routes  r  ON r.route_id    = t.route_id
     JOIN buses   bu ON bu.bus_id     = t.bus_id
     JOIN users   op ON op.user_id    = bu.operator_id
     JOIN tickets tk ON tk.booking_id = b.booking_id
     LEFT JOIN payments p ON p.booking_id = b.booking_id AND p.status = 'successful'
     WHERE b.booking_id = ? AND b.user_id = ?
       AND b.status IN ('confirmed', 'completed')"
);
$stmt->bind_param("ii", $booking_id, $user_id);
$stmt->execute();
$ticket = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$ticket) {
    $page_title = "Ticket not found";
    require "includes/header.php";
    echo '<div class="card">We could not find that ticket. ';
    echo '<a href="my_bookings.php">Go to my bookings</a></div>';
    require "includes/footer.php";
    exit;
}

// The passengers and their seats
$stmt = $conn->prepare(
    "SELECT s.seat_number, bs.passenger_name, bs.passenger_age
     FROM booking_seats bs
     JOIN seats s ON s.seat_id = bs.seat_id
     WHERE bs.booking_id = ?
     ORDER BY CAST(s.seat_number AS UNSIGNED)"
);
$stmt->bind_param("i", $booking_id);
$stmt->execute();
$passengers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$page_title = "Your e-ticket";
require "includes/header.php";
?>

<h1>Your e-ticket</h1>

<?php if (isset($_GET["new"])) { ?>
    <div class="alert alert-success">Payment received. Your seats are booked.</div>
<?php } ?>

<div class="ticket">
    <div class="ticket-head">
        <strong>E-TICKET</strong>
        <span>Booking reference: <strong><?php echo htmlspecialchars($ticket["reference"]); ?></strong></span>
    </div>

    <div class="ticket-body">
        <div class="ticket-route">
            <div class="place">
                <div class="place"><?php echo htmlspecialchars($ticket["origin"]); ?></div>
                <?php echo date("H:i", strtotime($ticket["departure_time"])); ?>
            </div>
            <div class="line"></div>
            <div class="place">
                <div class="place"><?php echo htmlspecialchars($ticket["destination"]); ?></div>
                <?php echo date("H:i", strtotime($ticket["arrival_time"])); ?>
            </div>
        </div>

        <div class="ticket-details">
            <div><small>Date</small><strong class="option"><?php echo date("D j M Y", strtotime($ticket["departure_time"])); ?></strong></div>
            <div><small>Bus</small><strong class="option"><?php echo htmlspecialchars($ticket["bus_type"]); ?> (<?php echo htmlspecialchars($ticket["plate_number"]); ?>)</strong></div>
            <div><small>Driver:</small><strong class= "option"><?php echo htmlspecialchars($ticket["operator_name"]); ?></small></div>
            <div><small>Status</small><strong class="option"><?php echo htmlspecialchars(ucfirst($ticket["status"])); ?></strong></div>
        </div>

        <table>
            <tr>
                <th>Seat</th>
                <th>Passenger</th>
                <th>Age</th>
            </tr>
            <?php foreach ($passengers as $p) { ?>
                <tr>
                    <td><?php echo htmlspecialchars($p["seat_number"]); ?></td>
                    <td><?php echo htmlspecialchars($p["passenger_name"]); ?></td>
                    <td><?php echo (int) $p["passenger_age"]; ?></td>
                </tr>
            <?php } ?>
        </table>

        <p class="option">
            <strong class="option">Paid: GHS <?php echo number_format($ticket["total_amount"], 2); ?></strong>
            by <?php echo htmlspecialchars($ticket["method"]); ?>
            (ref. <?php echo htmlspecialchars($ticket["transaction_ref"]); ?>)<br>
            <small class="option">Issued <?php echo date("j M Y, H:i", strtotime($ticket["issued_at"])); ?>.
            Show this ticket and your reference when boarding.</small>
        </p>
    </div>
</div>

<div class="no-print">
    <button type="button" class="btn" onclick="window.print()">Print or save as PDF</button>
    <a class="btn btn-secondary" href="my_bookings.php">My bookings</a>
</div>

<?php require "includes/footer.php"; ?>