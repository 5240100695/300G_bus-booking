<?php
require_once "../includes/admin_guard.php";
require_once "../includes/db.php";
require_once "../includes/csrf.php";

$trip_id = 0;
if (isset($_GET["trip_id"])) {
    $trip_id = (int) $_GET["trip_id"];
}

// ---------- 1. Find the trip ----------
// It must be scheduled, not departed yet, and on one of THIS user's buses.
$stmt = $conn->prepare(
    "SELECT t.trip_id, t.bus_id, t.departure_time, t.arrival_time, t.fare,
            r.origin, r.destination, bu.plate_number,
            (SELECT COUNT(*) FROM booking_seats bs WHERE bs.trip_id = t.trip_id) AS seats_sold
     FROM trips t
     JOIN routes r ON r.route_id = t.route_id
     JOIN buses bu ON bu.bus_id  = t.bus_id
     WHERE t.trip_id = ? AND t.status = 'scheduled' AND t.departure_time > NOW()
       AND (? = 0 OR bu.operator_id = ?)"
);
$stmt->bind_param("iii", $trip_id, $scope_id, $scope_id);
$stmt->execute();
$trip = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$trip) {
    $admin_page = "trips";
    $page_title = "Trip not found";
    require "../includes/header.php";
    require "../includes/admin_nav.php";
    echo '<div class="card">This trip does not exist, has already left, or is not yours. ';
    echo '<a href="trips.php">Back to trips</a></div>';
    require "../includes/footer.php";
    exit;
}

// What the form shows at first: the trip's current values.
// The "Y-m-d\TH:i" format is what the date-and-time box expects.
$errors = [];
$form = [
    "departure" => date("Y-m-d\TH:i", strtotime($trip["departure_time"])),
    "arrival"   => date("Y-m-d\TH:i", strtotime($trip["arrival_time"])),
    "fare"      => $trip["fare"],
];

// ---------- 2. The admin pressed "Save changes" ----------
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    csrf_check();

    $form["departure"] = trim($_POST["departure"]);
    $form["arrival"]   = trim($_POST["arrival"]);
    $form["fare"]      = trim($_POST["fare"]);

    $dep_ts = strtotime($form["departure"]);
    $arr_ts = strtotime($form["arrival"]);
    $fare   = (float) $form["fare"];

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

    // The bus must not be busy with ANOTHER trip at the new time
    if (empty($errors)) {
        $departure_sql = date("Y-m-d H:i:s", $dep_ts);
        $arrival_sql   = date("Y-m-d H:i:s", $arr_ts);

        $stmt = $conn->prepare(
            "SELECT COUNT(*) FROM trips
             WHERE bus_id = ? AND status = 'scheduled' AND trip_id <> ?
               AND departure_time < ? AND arrival_time > ?"
        );
        $stmt->bind_param("iiss", $trip["bus_id"], $trip_id, $arrival_sql, $departure_sql);
        $stmt->execute();
        $overlaps = $stmt->get_result()->fetch_row()[0];
        $stmt->close();

        if ($overlaps > 0) {
            $errors[] = "That bus already has another trip at that time.";
        }
    }

    if (empty($errors)) {
        $stmt = $conn->prepare(
            "UPDATE trips SET departure_time = ?, arrival_time = ?, fare = ? WHERE trip_id = ?"
        );
        $stmt->bind_param("ssdi", $departure_sql, $arrival_sql, $fare, $trip_id);
        $stmt->execute();
        $stmt->close();

        $_SESSION["flash_success"] = "Trip updated.";
        header("Location: trips.php");
        exit;
    }
}

$admin_page = "trips";
$page_title = "Edit trip";
require "../includes/header.php";
require "../includes/admin_nav.php";
?>

<p><a class = "trip-back" href="trips.php">&larr; Back to trips</a></p>
<h1>Edit trip</h1>

<div class="card">
    <strong><?php echo htmlspecialchars($trip["origin"]); ?> to <?php echo htmlspecialchars($trip["destination"]); ?></strong><br>
    Bus <?php echo htmlspecialchars($trip["plate_number"]); ?><br>
    <small>The route and bus cannot be changed. To use another bus or route, cancel this trip and add a new one.</small>
</div>

<?php if ($trip["seats_sold"] > 0) { ?>
    <div class="alert alert-error">
        <?php echo $trip["seats_sold"]; ?> seat(s) are already booked on this trip. Passengers will see the new
        time on their tickets. A new fare only applies to new bookings: people who already paid keep the price they paid.
    </div>
<?php } ?>

<?php if (!empty($errors)) { ?>
    <div class="alert alert-error">
        <?php foreach ($errors as $error) { ?>
            <div><?php echo htmlspecialchars($error); ?></div>
        <?php } ?>
    </div>
<?php } ?>

<form method="post" class="card form-narrow" style="margin-left: 0;">
    <div class="form-group">
        <label for="departure">Departure</label>
        <input type="datetime-local" id="departure" name="departure"
               value="<?php echo htmlspecialchars($form["departure"]); ?>">
    </div>

    <div class="form-group">
        <label for="arrival">Arrival</label>
        <input type="datetime-local" id="arrival" name="arrival"
               value="<?php echo htmlspecialchars($form["arrival"]); ?>">
    </div>

    <div class="form-group">
        <label for="fare">Fare (GHS)</label>
        <input type="number" id="fare" name="fare" step="0.01" min="0"
               value="<?php echo htmlspecialchars($form["fare"]); ?>">
    </div>

    <button type="submit" class="btn">Save changes</button>
    <a class="btn btn-secondary" href="trips.php">Cancel</a>
    <?php echo csrf_field(); ?>
</form>

<?php require_once "../includes/footer.php"; ?>