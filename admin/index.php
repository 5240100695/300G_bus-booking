<?php
require_once "../includes/admin_guard.php";
require_once "../includes/db.php";

// A small function that runs a query and returns its single number.
// Every query we give it contains this line, which means "everything, or only my buses":
//     (? = 0 OR bu.operator_id = ?)
// For an administrator $scope_id is 0, so all rows match.
// For an operator it is their user id, so only their buses match.
function get_number($conn, $sql, $scope_id)
{
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ii", $scope_id, $scope_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_row();
    $stmt->close();
    return $row[0];
}

$upcoming_trips = get_number($conn,
    "SELECT COUNT(*)
     FROM trips t
     JOIN buses bu ON bu.bus_id = t.bus_id
     WHERE t.departure_time > NOW() AND (? = 0 OR bu.operator_id = ?)",
    $scope_id);

$bookings_today = get_number($conn,
    "SELECT COUNT(*)
     FROM bookings b
     JOIN trips t  ON t.trip_id = b.trip_id
     JOIN buses bu ON bu.bus_id = t.bus_id
     WHERE DATE(b.created_at) = CURDATE()
       AND b.status IN ('confirmed', 'completed')
       AND (? = 0 OR bu.operator_id = ?)",
    $scope_id);

$payments_today = get_number($conn,
    "SELECT COALESCE(SUM(p.amount), 0)
     FROM payments p
     JOIN bookings b ON b.booking_id = p.booking_id
     JOIN trips t    ON t.trip_id    = b.trip_id
     JOIN buses bu   ON bu.bus_id    = t.bus_id
     WHERE p.status = 'successful' AND DATE(p.created_at) = CURDATE()
       AND (? = 0 OR bu.operator_id = ?)",
    $scope_id);

$cancelled_total = get_number($conn,
    "SELECT COUNT(*)
     FROM bookings b
     JOIN trips t  ON t.trip_id = b.trip_id
     JOIN buses bu ON bu.bus_id = t.bus_id
     WHERE b.status = 'cancelled' AND (? = 0 OR bu.operator_id = ?)",
    $scope_id);

// The 5 newest bookings
$stmt = $conn->prepare(
    "SELECT b.reference, b.status, b.total_amount,
            u.full_name, r.origin, r.destination, t.departure_time
     FROM bookings b
     JOIN users  u  ON u.user_id  = b.user_id
     JOIN trips  t  ON t.trip_id  = b.trip_id
     JOIN routes r  ON r.route_id = t.route_id
     JOIN buses  bu ON bu.bus_id  = t.bus_id
     WHERE b.status IN ('confirmed', 'completed', 'cancelled')
       AND (? = 0 OR bu.operator_id = ?)
     ORDER BY b.booking_id DESC
     LIMIT 5"
);
$stmt->bind_param("ii", $scope_id, $scope_id);
$stmt->execute();
$recent = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$admin_page = "dashboard";
$page_title = "Admin dashboard";
require "../includes/header.php";
require "../includes/admin_nav.php";
?>

<h1>Dashboard</h1>

<div class="stats">
    <div class="stat"><small>Upcoming trips</small><strong><?php echo $upcoming_trips; ?></strong></div>
    <div class="stat"><small>Bookings today</small><strong><?php echo $bookings_today; ?></strong></div>
    <div class="stat"><small>Payments today</small><strong>GHS <?php echo number_format($payments_today, 2); ?></strong></div>
    <div class="stat"><small>Cancelled bookings</small><strong><?php echo $cancelled_total; ?></strong></div>
</div>

<h2>Latest bookings</h2>

<?php if (count($recent) == 0) { ?>
    <div class="card">No bookings yet.</div>
<?php } else { ?>
    <div class="table-wrap">
    <table class="table">
        <tr>
            <th>Reference</th>
            <th>Passenger</th>
            <th>Trip</th>
            <th>Total</th>
            <th>Status</th>
        </tr>
        <?php foreach ($recent as $b) { ?>
            <tr>
                <td><?php echo htmlspecialchars($b["reference"]); ?></td>
                <td><?php echo htmlspecialchars($b["full_name"]); ?></td>
                <td>
                    <?php echo htmlspecialchars($b["origin"]); ?> to <?php echo htmlspecialchars($b["destination"]); ?>,
                    <?php echo date("j M Y, H:i", strtotime($b["departure_time"])); ?>
                </td>
                <td>GHS <?php echo number_format($b["total_amount"], 2); ?></td>
                <td><span class="badge badge-<?php echo htmlspecialchars($b["status"]); ?>"><?php echo htmlspecialchars(ucfirst($b["status"])); ?></span></td>
            </tr>
        <?php } ?>
    </table>
    </div>
<?php } ?>

<?php require_once "../includes/footer.php"; ?>