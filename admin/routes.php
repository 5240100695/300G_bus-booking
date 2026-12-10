<?php
require_once "../includes/admin_guard.php";
require_once "../includes/db.php";
require_once "../includes/csrf.php";

// Routes are managed by administrators only
if (!$is_admin) {
    http_response_code(403);
    echo "<p>Access denied. Only administrators can manage routes. ";
    echo "<a href='index.php'>Back to the dashboard</a></p>";
    exit;
}

$errors = [];
$origin = "";
$destination = "";
// The towns an administrator can choose from. To allow a new town, add it here.
$places = [
"Accra", "Aflao", "Bolgatanga", "Cape Coast", "Ho", "Hohoe", "Kasoa",
"Koforidua", "Kumasi", "Nkawkaw", "Obuasi", "Sekondi", "Sunyani",
"Takoradi", "Tamale", "Techiman", "Tema", "Wa", "Winneba", "Yendi",
];

// ---------- 1. Delete a route ----------
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST["delete_route"])) {
    csrf_check();

    $route_id = (int) $_POST["delete_route"];

    $stmt = $conn->prepare("SELECT COUNT(*) FROM trips WHERE route_id = ?");
    $stmt->bind_param("i", $route_id);
    $stmt->execute();
    $trip_count = $stmt->get_result()->fetch_row()[0];
    $stmt->close();

    if ($trip_count > 0) {
        $_SESSION["flash_error"] = "That route has trips, so it cannot be deleted.";
    } else {
        $stmt = $conn->prepare("DELETE FROM routes WHERE route_id = ?");
        $stmt->bind_param("i", $route_id);
        $stmt->execute();
        $stmt->close();
        $_SESSION["flash_success"] = "Route deleted.";
    }

    header("Location: routes.php");
    exit;
}

// ---------- 2. Add a route ----------
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST["add_route"])) {
    csrf_check();

   $origin = trim($_POST["origin"]);
   $destination = trim($_POST["destination"]);

if ($origin == "" || $destination == "")
 {
$errors[] = "Please choose both the starting place and the destination.";
 } elseif ($origin == $destination) { 

$errors[] = "The starting place and destination cannot be the same.";
} elseif (!in_array($origin,$places) || !in_array($destination,$places)) {
$errors[] = "Please choose places from the lists.";
}

    if (empty($errors)) {
        try {
            $stmt = $conn->prepare("INSERT INTO routes (origin, destination) VALUES (?, ?)");
            $stmt->bind_param("ss", $origin, $destination);
            $stmt->execute();
            $stmt->close();

            $_SESSION["flash_success"] = "Route $origin to $destination added.";
            header("Location: routes.php");
            exit;
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() == 1062) {
                $errors[] = "That route already exists.";
            } else {
                $errors[] = "Something went wrong. Please try again.";
            }
        }
    }
}

// ---------- 3. Data for the page ----------
$routes = $conn->query(
    "SELECT r.route_id, r.origin, r.destination,
            (SELECT COUNT(*) FROM trips t WHERE t.route_id = r.route_id) AS trip_count
     FROM routes r
     ORDER BY r.origin, r.destination"
)->fetch_all(MYSQLI_ASSOC);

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

$admin_page = "routes";
$page_title = "Manage routes";
require "../includes/header.php";
require "../includes/admin_nav.php";
?>

<h1>Routes</h1>

<?php if ($flash_success != "") { ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($flash_success); ?></div>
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
    <h2>Add a route</h2>
    <div class="form-row">
        <div class="form-group">
            <label for="origin">From</label>
            <select class="option" id="origin" name="origin">
                <option value="">Choose a place</option>
                    <?php foreach ($places as $place) { ?>
                    <option class="option" value="<?php echo htmlspecialchars($place); ?>"
                        <?php if ($origin == $place) {echo "selected"; } ?>>
                        <?php echo htmlspecialchars($place); ?>
                    </option>   
                <?php } ?>
            </select>
        </div>
    <div class="form-group">
        <label for="destination">To</label>
        <select class="option" id="destination" name="destination">
            <option value="">Choose a place</option>
            <?php foreach ($places as $place) { ?>
            <option class="option" value="<?php echo htmlspecialchars($place); ?>"
            <?php if($destination == $place) {echo "Selected"; } ?>>
            <?php echo htmlspecialchars($place); ?>
            </option>
            <?php } ?>
        </select>
    </div>
    </div><button type="submit" name="add_route" value="1" class="btn">Add route</button></div>
    <?php echo csrf_field(); ?>
    </form>
    <h2>All routes</h2>
        <?php if (count($routes) == 0) { ?>
    <div class="card">No routes yet.</div>
    <?php } else { ?>
    <div class="table-wrap">
    <table>
        <tr>
            <th>From</th>
            <th>To</th>
            <th>Trips</th>
            <th></th>
        </tr>
        <?php foreach ($routes as $r) { ?>
            <tr>
                <td><?php echo htmlspecialchars($r["origin"]); ?></td>
                <td><?php echo htmlspecialchars($r["destination"]); ?></td>
                <td><?php echo $r["trip_count"]; ?></td>
                <td>
                    <?php if ($r["trip_count"] == 0) { ?>
                        <form method="post" onsubmit="return confirm('Delete this route?');">
                            <button type="submit" name="delete_route" value="<?php echo $r["route_id"]; ?>"
                                    class="btn btn-danger btn-small">Delete</button>
                                    <?php echo csrf_field(); ?>
                        </form>
                    <?php } ?>
                </td>
            </tr>
        <?php } ?>
    </table>
    </div>
    <?php echo csrf_field(); ?>
</form>
<?php } ?>

<?php require_once "../includes/footer.php"; ?>