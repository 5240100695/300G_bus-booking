<?php
session_start();
// Only logged-in people can search
if (!isset($_SESSION["user_id"])) {
    header("Location: login.php");
    exit;
}
require "includes/db.php";
require "includes/functions.php";      // NEW

release_expired_holds($conn);          // NEW: so the seat counts below are correct

// Fill the "From" and "To" drop-down lists from the routes table
$origins      = $conn->query("SELECT DISTINCT origin FROM routes ORDER BY origin")
                     ->fetch_all(MYSQLI_ASSOC);
$destinations = $conn->query("SELECT DISTINCT destination FROM routes ORDER BY destination")
                     ->fetch_all(MYSQLI_ASSOC);

// NEW: the only ways the results may be sorted.
// The user picks a KEY (time, price or seats). We choose the real SQL ourselves,
// so nothing the user types ever goes into the SQL text.
$sort_options = [
    "time"  => "t.departure_time ASC",
    "price" => "t.fare ASC",
    "seats" => "(bu.capacity - seats_sold) DESC",
];
$sort = "time";
if (isset($_GET["sort"]) && isset($sort_options[$_GET["sort"]])) {
    $sort = $_GET["sort"];
}

$origin      = "";
$destination = "";
$date        = "";
$searched    = false;
$trips       = [];
$error       = "";

if (isset($_GET["origin"])) {
    $searched    = true;
    $origin      = trim($_GET["origin"]);
    $destination = trim($_GET["destination"]);
    $date        = trim($_GET["date"]);

    if ($origin == "" || $destination == "" || $date == "") {
        $error = "Please choose where from, where to and a travel date.";
    } elseif ($origin == $destination) {
        $error = "The starting place and destination cannot be the same.";
    } else {
        // NEW: also fetches the bus capacity and how many seats are already sold,
        // and only shows scheduled trips that have not left yet
        $stmt = $conn->prepare(
            "SELECT t.trip_id, t.departure_time, t.arrival_time, t.fare,
                    bu.bus_type, bu.plate_number, bu.capacity,
                    (SELECT COUNT(*) FROM booking_seats bs WHERE bs.trip_id = t.trip_id) AS seats_sold
             FROM trips t
             JOIN routes r  ON r.route_id = t.route_id
             JOIN buses  bu ON bu.bus_id  = t.bus_id
             WHERE r.origin = ? AND r.destination = ? AND DATE(t.departure_time) = ?
               AND t.status = 'scheduled' AND t.departure_time > NOW()
             ORDER BY " . $sort_options[$sort]
        );
        $stmt->bind_param("sss", $origin, $destination, $date);
        $stmt->execute();
        $trips = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}

// NEW: the search values, ready to be put into the sort links
$search_values = ["origin" => $origin, "destination" => $destination, "date" => $date];

$page_title = "Search buses";
require "includes/header.php";
?>

<h1>Search buses</h1>

<form method="get" class="card">
    <div class="form-row">

        <div class="form-group">
            <label for="origin">From</label>
            <select  class = option id="origin" name="origin">
                <option value="">Choose a place</option>
                <?php foreach ($origins as $row) { ?>
                    <option class = "option" value="<?php echo htmlspecialchars($row["origin"]); ?>"
                        <?php if ($origin == $row["origin"]) { echo "selected"; } ?>>
                        <?php echo htmlspecialchars($row["origin"]); ?>
                    </option>
                <?php } ?>
            </select>
        </div>

        <div class="form-group">
            <label for="destination">To</label>
            <select class = "option" id="destination" name="destination">
                <option value="">Choose a place</option>
                <?php foreach ($destinations as $row) { ?>
                    <option class = option value="<?php echo htmlspecialchars($row["destination"]); ?>"
                        <?php if ($destination == $row["destination"]) { echo "selected"; } ?>>
                        <?php echo htmlspecialchars($row["destination"]); ?>
                    </option>
                <?php } ?>
            </select>
        </div>

        <div class="form-group">
            <label for="date">Travel date</label>
            <input class = option type="date" id="date" name="date"
                   value="<?php echo htmlspecialchars($date); ?>">
        </div>

        <button type="submit" class="btn">Search buses</button>
    </div>
</form>

<?php if ($error != "") { ?>
    <div class="alert alert-error"><?php echo htmlspecialchars($error); ?></div>
<?php } ?>

<?php if ($searched && $error == "") { ?>

    <h2><?php echo htmlspecialchars($origin); ?> to <?php echo htmlspecialchars($destination); ?>
        on <?php echo date("D j M Y", strtotime($date)); ?></h2>

    <?php if (count($trips) == 0) { ?>
        <div class="card">No buses found for this route and date. Try another date.</div>
    <?php } else { ?>

        <!-- NEW: sort buttons. Each one is a link to this same page with ?sort=... added -->
        <div class="tabs">
            <span style="align-self: center; font-weight: bold;">Sort by</span>
            <a class="tab <?php if ($sort == "time") { echo "active"; } ?>"
               href="search.php?<?php echo htmlspecialchars(http_build_query($search_values + ["sort" => "time"])); ?>">Departure time</a>
            <a class="tab <?php if ($sort == "price") { echo "active"; } ?>"
               href="search.php?<?php echo htmlspecialchars(http_build_query($search_values + ["sort" => "price"])); ?>">Price</a>
            <a class="tab <?php if ($sort == "seats") { echo "active"; } ?>"
               href="search.php?<?php echo htmlspecialchars(http_build_query($search_values + ["sort" => "seats"])); ?>">Seats left</a>
        </div>

        <div class="table-wrap">
        <table>
            <tr>
                <th>Bus</th>
                <th>Departs</th>
                <th>Arrives</th>
                <th>Fare</th>
                <th>Seats left</th>
                <th></th>
            </tr>
            <?php foreach ($trips as $trip) {
                $seats_left = $trip["capacity"] - $trip["seats_sold"];      // NEW
            ?>
                <tr>
                    <td>
                        <?php echo htmlspecialchars($trip["bus_type"]); ?><br>
                        <small><?php echo htmlspecialchars($trip["plate_number"]); ?></small>
                    </td>
                    <td><?php echo date("H:i", strtotime($trip["departure_time"])); ?></td>
                    <td><?php echo date("H:i", strtotime($trip["arrival_time"])); ?></td>
                    <td>GHS <?php echo number_format($trip["fare"], 2); ?></td>
                    <td>
                        <?php if ($seats_left == 0) { ?>
                            <strong style="color: #8A2B2B;">Sold out</strong>
                        <?php } elseif ($seats_left <= 3) { ?>
                            <strong style="color: #8A2B2B;">Only <?php echo $seats_left; ?> left</strong>
                        <?php } else { ?>
                            <?php echo $seats_left; ?> of <?php echo $trip["capacity"]; ?>
                        <?php } ?>
                    </td>
                    <td>
                        <?php if ($seats_left == 0) { ?>
                            <button type="button" class="btn" disabled>Full</button>
                        <?php } else { ?>
                            <a class="btn" href="seats.php?trip_id=<?php echo $trip["trip_id"]; ?>">Select seats</a>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
        </table>
        </div>
    <?php } ?>

<?php } ?>

<?php require "includes/footer.php"; ?>