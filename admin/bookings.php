<?php
require_once "../includes/admin_guard.php";
require_once "../includes/db.php";

// Picks one of three badge colours from a status word
function badge_class($label)
{
    $label = strtolower($label);
    if (in_array($label, ["confirmed", "paid", "successful"])) {
        return "confirmed";        // blue
    }
    if (in_array($label, ["cancelled", "failed", "refunded"])) {
        return "cancelled";        // red
    }
    return "completed";            // grey
}

// ---------- 1. What did the staff member ask for? ----------
$q = "";
if (isset($_GET["q"])) {
    $q = trim($_GET["q"]);
}
$like = "%" . $q . "%";

$statuses = ["Confirmed", "Completed", "Pending", "Cancelled", "Expired"];
$status_filter = "";
if (isset($_GET["status"]) && in_array($_GET["status"], $statuses)) {
    $status_filter = $_GET["status"];
}

// ---------- 2. Get the bookings ----------
// The two subqueries fetch the seat list and the latest payment of each booking.
// "(? = '' OR ...)" means: if nothing was typed, accept every row.
$stmt = $conn->prepare(
    "SELECT b.booking_id, b.reference, b.status, b.total_amount,
            u.full_name, r.origin, r.destination, t.departure_time,
            (SELECT GROUP_CONCAT(s.seat_number ORDER BY CAST(s.seat_number AS UNSIGNED) SEPARATOR ', ')
               FROM booking_seats bs
               JOIN seats s ON s.seat_id = bs.seat_id
              WHERE bs.booking_id = b.booking_id) AS seats,
            (SELECT p.status FROM payments p
              WHERE p.booking_id = b.booking_id
              ORDER BY p.payment_id DESC LIMIT 1) AS payment_status
     FROM bookings b
     JOIN users  u  ON u.user_id  = b.user_id
     JOIN trips  t  ON t.trip_id  = b.trip_id
     JOIN routes r  ON r.route_id = t.route_id
     JOIN buses  bu ON bu.bus_id  = t.bus_id
     WHERE (? = 0 OR bu.operator_id = ?)
       AND (? = '' OR b.reference LIKE ? OR u.full_name LIKE ?)
     ORDER BY b.booking_id DESC
     LIMIT 200"
);
$stmt->bind_param("iisss", $scope_id, $scope_id, $q, $like, $like);
$stmt->execute();
$all_bookings = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Work out the status to show, then keep the rows that match the status filter
$bookings = [];
foreach ($all_bookings as $b) {
    if ($b["status"] == "confirmed" && strtotime($b["departure_time"]) < time()) {
        $b["label"] = "Completed";
    } else {
        $b["label"] = ucfirst($b["status"]);
    }

    $payment_words = [
        "successful" => "Paid",
        "failed"     => "Failed",
        "refunded"   => "Refunded",
        "pending"    => "Pending",
    ];
    if ($b["payment_status"] === null) {
        $b["payment_label"] = "None";
    } else {
        $b["payment_label"] = $payment_words[$b["payment_status"]];
    }

    if ($status_filter == "" || $status_filter == $b["label"]) {
        $bookings[] = $b;
    }
}

// ---------- 3. The 10 latest payments ----------
$stmt = $conn->prepare(
    "SELECT p.amount, p.method, p.status, p.transaction_ref, p.created_at,
            b.reference, u.full_name
     FROM payments p
     JOIN bookings b ON b.booking_id = p.booking_id
     JOIN users    u ON u.user_id    = b.user_id
     JOIN trips    t ON t.trip_id    = b.trip_id
     JOIN buses   bu ON bu.bus_id    = t.bus_id
     WHERE (? = 0 OR bu.operator_id = ?)
     ORDER BY p.payment_id DESC
     LIMIT 10"
);
$stmt->bind_param("ii", $scope_id, $scope_id);
$stmt->execute();
$payments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$admin_page = "bookings";
$page_title = "Bookings and payments";
require "../includes/header.php";
require "../includes/admin_nav.php";
?>

<h1>Bookings and payments</h1>

<form method="get" class="card">
    <div class="form-row">
        <div class="form-group">
            <label for="q">Search</label>
            <input class="option" type="text" id="q" name="q" placeholder="Reference or passenger name"
                   value="<?php echo htmlspecialchars($q); ?>">
        </div>

        <div class="form-group">
            <label for="status">Status</label>
            <select class="option"  id="status" name="status">
                <option value="">All</option>
                <?php foreach ($statuses as $s) { ?>
                    <option class="option"  value="<?php echo $s; ?>" <?php if ($status_filter == $s) { echo "selected"; } ?>>
                        <?php echo $s; ?>
                    </option>
                <?php } ?>
            </select>
        </div>

        <button type="submit" class="btn">Filter</button>
        <a class="btn btn-secondary" href="bookings.php">Clear</a>
    </div>
</form>

<?php if (count($bookings) == 0) { ?>
    <div class="card">No bookings match.</div>
<?php } else { ?>
    <div class="table-wrap">
    <table>
        <tr>
            <th>Reference</th>
            <th>Passenger</th>
            <th>Trip</th>
            <th>Seats</th>
            <th>Total</th>
            <th>Payment</th>
            <th>Status</th>
        </tr>
        <?php foreach ($bookings as $b) { ?>
            <tr>
                <td><?php echo htmlspecialchars($b["reference"]); ?></td>
                <td><?php echo htmlspecialchars($b["full_name"]); ?></td>
                <td>
                    <?php echo htmlspecialchars($b["origin"]); ?> to <?php echo htmlspecialchars($b["destination"]); ?><br>
                    <small><?php echo date("D j M Y, H:i", strtotime($b["departure_time"])); ?></small>
                </td>
                <td><?php echo $b["seats"] != "" ? htmlspecialchars($b["seats"]) : "-"; ?></td>
                <td>GHS <?php echo number_format($b["total_amount"], 2); ?></td>
                <td><span class="badge badge-<?php echo badge_class($b["payment_label"]); ?>"><?php echo $b["payment_label"]; ?></span></td>
                <td><span class="badge badge-<?php echo badge_class($b["label"]); ?>"><?php echo $b["label"]; ?></span></td>
            </tr>
        <?php } ?>
    </table>
    </div>
<?php } ?>

<h2 style="margin-top: 32px;">Latest payments</h2>

<?php if (count($payments) == 0) { ?>
    <div class="card">No payments yet.</div>
<?php } else { ?>
    <div class="table-wrap">
    <table>
        <tr>
            <th>Date</th>
            <th>Booking</th>
            <th>Passenger</th>
            <th>Method</th>
            <th>Amount</th>
            <th>Status</th>
            <th>Reference</th>
        </tr>
        <?php foreach ($payments as $p) { ?>
            <tr>
                <td><?php echo date("j M Y, H:i", strtotime($p["created_at"])); ?></td>
                <td><?php echo htmlspecialchars($p["reference"]); ?></td>
                <td><?php echo htmlspecialchars($p["full_name"]); ?></td>
                <td><?php echo htmlspecialchars($p["method"]); ?></td>
                <td>GHS <?php echo number_format($p["amount"], 2); ?></td>
                <td><span class="badge badge-<?php echo badge_class($p["status"]); ?>"><?php echo htmlspecialchars(ucfirst($p["status"])); ?></span></td>
                <td><?php echo htmlspecialchars($p["transaction_ref"]); ?></td>
            </tr>
        <?php } ?>
    </table>
    </div>
<?php } ?>

<?php require_once "../includes/footer.php"; ?>