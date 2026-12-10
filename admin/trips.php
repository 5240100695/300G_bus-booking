<?php
require_once "../includes/admin_guard.php";
require_once "../includes/db.php";
require_once "../includes/csrf.php";

$errors = [];

// What the "Add trip" form currently contains (kept if there is a mistake)
$form = ["route_id" => "", "bus_id" => "", "departure" => "", "arrival" => "", "fare" => ""];

// ---------- 1. Cancel a trip ----------
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST["cancel_trip"])) {
    csrf_check();

    $trip_id = (int) $_POST["cancel_trip"];

    // The trip must be scheduled, in the future, and on one of THIS user's buses
    $stmt = $conn->prepare(
        "SELECT t.trip_id
         FROM trips t
         JOIN buses bu ON bu.bus_id = t.bus_id
         WHERE t.trip_id = ? AND t.status = 'scheduled' AND t.departure_time > NOW()
           AND (? = 0 OR bu.operator_id = ?)"
    );
    $stmt->bind_param("iii", $trip_id, $scope_id, $scope_id);
    $stmt->execute();
    $found = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($found) {
        $conn->begin_transaction();

        // a. Refund every paid booking on this trip in full (the order matters:
        //    we do this BEFORE changing the booking statuses)
        $stmt = $conn->prepare(
            "INSERT INTO payments (booking_id, amount, method, status, transaction_ref)
             SELECT booking_id, total_amount, 'Refund', 'refunded',
                    CONCAT('REFT', booking_id, '-', UNIX_TIMESTAMP())
             FROM bookings
             WHERE trip_id = ? AND status = 'confirmed'"
        );
        $stmt->bind_param("i", $trip_id);
        $stmt->execute();
        $refunded = $stmt->affected_rows;      // how many bookings were refunded
        $stmt->close();

        // b. Cancel the bookings
        $stmt = $conn->prepare(
            "UPDATE bookings SET status = 'cancelled'
             WHERE trip_id = ? AND status IN ('pending', 'confirmed')"
        );
        $stmt->bind_param("i", $trip_id);
        $stmt->execute();
        $stmt->close();

        // c. Free the seats
        $stmt = $conn->prepare("DELETE FROM booking_seats WHERE trip_id = ?");
        $stmt->bind_param("i", $trip_id);
        $stmt->execute();
        $stmt->close();

        // d. Cancel the trip itself
        $stmt = $conn->prepare("UPDATE trips SET status = 'cancelled' WHERE trip_id = ?");
        $stmt->bind_param("i", $trip_id);
        $stmt->execute();
        $stmt->close();

        $conn->commit();

        $_SESSION["flash_success"] = "Trip cancelled. $refunded booking(s) were refunded in full.";
    } else {
        $_SESSION["flash_error"] = "That trip cannot be cancelled.";
    }

    header("Location: trips.php");
    exit;
}

// ---------- 2. Add a trip ----------
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST["add_trip"])) {

    $form["route_id"]  = trim($_POST["route_id"]);
    $form["bus_id"]    = trim($_POST["bus_id"]);
    $form["departure"] = trim($_POST["departure"]);
    $form["arrival"]   = trim($_POST["arrival"]);
    $form["fare"]      = trim($_POST["fare"]);

    $route_id = (int) $form["route_id"];
    $bus_id   = (int) $form["bus_id"];
    $fare     = (float) $form["fare"];
    $dep_ts   = strtotime($form["departure"]);     // false if it is not a real date
    $arr_ts   = strtotime($form["arrival"]);

    if ($route_id == 0) {
        $errors[] = "Please choose a route.";
    }
    if ($bus_id == 0) {
        $errors[] = "Please choose a bus.";
    }
    if ($dep_ts === false) {
        $errors[] = "Please enter the departure date and time.";
    } elseif ($dep_ts <= time()) {
        $errors[] = "The departure must be in the future.";
    }
    if ($arr_ts === false) {
        $errors[] = "Please enter the arrival date and time.";
    } elseif ($dep_ts !== false && $arr_ts <= $dep_ts) {
        $errors[] = "The arrival must be after the departure.";
    }
    if ($fare <= 0) {
        $errors[] = "The fare must be more than 0.";
    }

    if (empty($errors)) {
        $departure_sql = date("Y-m-d H:i:s", $dep_ts);
        $arrival_sql   = date("Y-m-d H:i:s", $arr_ts);

        // Does the route exist?
        $stmt = $conn->prepare("SELECT route_id FROM routes WHERE route_id = ?");
        $stmt->bind_param("i", $route_id);
        $stmt->execute();
        if (!$stmt->get_result()->fetch_assoc()) {
            $errors[] = "That route does not exist.";
        }
        $stmt->close();

        // Does the bus exist, and is it allowed for this user?
        $stmt = $conn->prepare(
            "SELECT bus_id FROM buses WHERE bus_id = ? AND (? = 0 OR operator_id = ?)"
        );
        $stmt->bind_param("iii", $bus_id, $scope_id, $scope_id);
        $stmt->execute();
        if (!$stmt->get_result()->fetch_assoc()) {
            $errors[] = "You cannot use that bus.";
        }
        $stmt->close();
    }

    // A bus cannot be in two places at once: look for trips that overlap in time
    if (empty($errors)) {
        $stmt = $conn->prepare(
            "SELECT COUNT(*) FROM trips
             WHERE bus_id = ? AND status = 'scheduled'
               AND departure_time < ? AND arrival_time > ?"
        );
        $stmt->bind_param("iss", $bus_id, $arrival_sql, $departure_sql);
        $stmt->execute();
        $overlaps = $stmt->get_result()->fetch_row()[0];
        $stmt->close();

        if ($overlaps > 0) {
            $errors[] = "That bus already has a trip at that time.";
        }
    }

    if (empty($errors)) {
        $stmt = $conn->prepare(
            "INSERT INTO trips (route_id, bus_id, departure_time, arrival_time, fare)
             VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->bind_param("iissd", $route_id, $bus_id, $departure_sql, $arrival_sql, $fare);
        $stmt->execute();
        $stmt->close();

        $_SESSION["flash_success"] = "Trip added.";
        header("Location: trips.php");
        exit;
    }
}

// ---------- 3. Data for the page ----------
$routes = $conn->query("SELECT route_id, origin, destination FROM routes ORDER BY origin, destination")
               ->fetch_all(MYSQLI_ASSOC);

$stmt = $conn->prepare(
    "SELECT bus_id, plate_number, bus_type, capacity FROM buses
     WHERE (? = 0 OR operator_id = ?) ORDER BY plate_number"
);
$stmt->bind_param("ii", $scope_id, $scope_id);
$stmt->execute();
$buses = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// The (SELECT COUNT(*) ...) inside the query counts the seats sold on each trip
$stmt = $conn->prepare(
    "SELECT t.trip_id, t.departure_time, t.arrival_time, t.fare, t.status,
            r.origin, r.destination, bu.plate_number, bu.capacity,
            (SELECT COUNT(*) FROM booking_seats bs WHERE bs.trip_id = t.trip_id) AS seats_sold
     FROM trips t
     JOIN routes r ON r.route_id = t.route_id
     JOIN buses bu ON bu.bus_id  = t.bus_id
     WHERE (? = 0 OR bu.operator_id = ?)
     ORDER BY t.departure_time DESC"
);
$stmt->bind_param("ii", $scope_id, $scope_id);
$stmt->execute();
$trips = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// One-time messages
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

$admin_page = "trips";
$page_title = "Manage trips";
require "../includes/header.php";
require "../includes/admin_nav.php";
?>

<h1>Trips</h1>

<?php if ($flash_success != "") { ?>
    <div  class="alert alert-success"><?php echo htmlspecialchars($flash_success); ?></div>
<?php } ?>
<?php if ($flash_error != "") { ?>
    <div class="alert alert-error"><?php echo htmlspecialchars($flash_error); ?></div>
<?php } ?>
<?php if (!empty($errors)) { ?>
    <div class="alert alert-error">
        <?php foreach ($errors as $error) { ?>
            <div><?php echo htmlspecialchars($error); ?></div>
        <?php } ?>
    </div>
<?php } ?>

<form method="post" class="card">
    <?php echo csrf_field(); ?>
    <h2>Add a trip</h2>
    <div class="form-row">

        <div class="form-group">
            <label for="route_id">Route</label>
            <select class = option id="route_id" name="route_id">
                <option value="">Choose a route</option>
                <?php foreach ($routes as $r) { ?>
                    <option class = option value="<?php echo $r["route_id"]; ?>"
                        <?php if ($form["route_id"] == $r["route_id"]) { echo "selected"; } ?>>
                        <?php echo htmlspecialchars($r["origin"]); ?> to <?php echo htmlspecialchars($r["destination"]); ?>
                    </option>
                <?php } ?>
            </select>
        </div>

        <div class="form-group">
            <label for="bus_id">Bus</label>
            <select class = option id="bus_id" name="bus_id">
                <option   value="">Choose a bus</option>
                <?php foreach ($buses as $bu) { ?>
                    <option class = option value="<?php echo $bu["bus_id"]; ?>"
                        <?php if ($form["bus_id"] == $bu["bus_id"]) { echo "selected"; } ?>>
                        <?php echo htmlspecialchars($bu["plate_number"]); ?>
                        (<?php echo htmlspecialchars($bu["bus_type"]); ?>, <?php echo $bu["capacity"]; ?> seats)
                    </option>
                <?php } ?>
            </select>
        </div>

        <div class="form-group">
            <label for="departure">Departure</label>
            <input class = option type="datetime-local" id="departure" name="departure"
                   value="<?php echo htmlspecialchars($form["departure"]); ?>">
        </div>

        <div class="form-group">
            <label for="arrival">Arrival</label>
            <input class = option type="datetime-local" id="arrival" name="arrival"
                   value="<?php echo htmlspecialchars($form["arrival"]); ?>">
        </div>

        <div class="form-group">
            <label for="fare">Fare (GHS)</label>
            <input class = option type="number" id="fare" name="fare" step="0.01" min="0"
                   value="<?php echo htmlspecialchars($form["fare"]); ?>">
        </div>

        <button type="submit" name="add_trip" value="1" class="btn">Add trip</button>
    </div>
</form>

<h2>All trips</h2>

<?php if (count($trips) == 0) { ?>
    <div class="card">No trips yet.</div>
<?php } else { ?>
    <div class="table-wrap">
    <table>
        <tr>
            <th>Route</th>
            <th>Bus</th>
            <th>Departure</th>
            <th>Fare</th>
            <th>Seats sold</th>
            <th>Status</th>
            <th>Action</th>
        </tr>
        <?php foreach ($trips as $t) {
            $in_future = strtotime($t["departure_time"]) > time();

            if ($t["status"] == "cancelled") {
                $label = "Cancelled";
                $badge = "cancelled";
            } elseif ($in_future) {
                $label = "Scheduled";
                $badge = "confirmed";
            } else {
                $label = "Departed";
                $badge = "completed";
            }
        ?>
            <tr>
                <td><?php echo htmlspecialchars($t["origin"]); ?> to <?php echo htmlspecialchars($t["destination"]); ?></td>
                <td><?php echo htmlspecialchars($t["plate_number"]); ?></td>
                <td><?php echo date("D j M Y, H:i", strtotime($t["departure_time"])); ?></td>
                <td>GHS <?php echo number_format($t["fare"], 2); ?></td>
                <td><?php echo $t["seats_sold"]; ?> of <?php echo $t["capacity"]; ?></td>
                <td><span class="badge badge-<?php echo $badge; ?>"><?php echo $label; ?></span></td>
                                <td>
                    <?php if ($label == "Scheduled") { ?>
                        <div class="actions">
                            <a  class="btn btn-secondary btn-small" href="edit_trip.php?trip_id=<?php echo $t["trip_id"]; ?>">Edit</a>
                            <form method="post"
                                  onsubmit="return confirm('Cancel this trip? Every passenger booked on it will be refunded in full.');">
                                <button type="submit" name="cancel_trip" value="<?php echo $t["trip_id"]; ?>"
                                        class="btn btn-danger btn-small">Cancel trip</button>
                                        <?php echo csrf_field(); ?>
                            </form>
                        </div>
                    <?php } ?>
                </td>
            </tr>
        <?php } ?>
    </table>
    </div>
<?php } ?>

<?php require_once "../includes/footer.php"; ?>