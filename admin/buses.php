<?php
require_once "../includes/admin_guard.php";
require_once "../includes/db.php";
require_once "../includes/csrf.php";

$errors = [];
$form   = ["plate_number" => "", "bus_type" => "Standard", "capacity" => "", "operator_id" => ""];

// ---------- 1. Delete a bus ----------
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST["delete_bus"])) {

    $bus_id = (int) $_POST["delete_bus"];

    // The bus must be this user's, and must have no trips at all
    $stmt = $conn->prepare(
        "SELECT bu.bus_id,
                (SELECT COUNT(*) FROM trips t WHERE t.bus_id = bu.bus_id) AS trip_count
         FROM buses bu
         WHERE bu.bus_id = ? AND (? = 0 OR bu.operator_id = ?)"
    );
    $stmt->bind_param("iii", $bus_id, $scope_id, $scope_id);
    $stmt->execute();
    $bus = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$bus) {
        $_SESSION["flash_error"] = "Bus not found.";
    } elseif ($bus["trip_count"] > 0) {
        $_SESSION["flash_error"] = "That bus has trips, so it cannot be deleted.";
    } else {
        $conn->begin_transaction();

        $stmt = $conn->prepare("DELETE FROM seats WHERE bus_id = ?");
        $stmt->bind_param("i", $bus_id);
        $stmt->execute();
        $stmt->close();

        $stmt = $conn->prepare("DELETE FROM buses WHERE bus_id = ?");
        $stmt->bind_param("i", $bus_id);
        $stmt->execute();
        $stmt->close();

        $conn->commit();
        $_SESSION["flash_success"] = "Bus deleted.";
    }

    header("Location: buses.php");
    exit;
}

// ---------- 2. Add a bus ----------
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST["add_bus"])) {
    csrf_check();

    $form["plate_number"] = trim($_POST["plate_number"]);
    $form["bus_type"]     = trim($_POST["bus_type"]);
    $form["capacity"]     = trim($_POST["capacity"]);

    $plate    = strtoupper($form["plate_number"]);
    $type     = $form["bus_type"];
    $capacity = (int) $form["capacity"];

    // An administrator chooses the operator. An operator always uses their own id.
    if ($is_admin) {
        $form["operator_id"] = isset($_POST["operator_id"]) ? trim($_POST["operator_id"]) : "";
        $operator_id = (int) $form["operator_id"];
    } else {
        $operator_id = $_SESSION["user_id"];
    }

    if ($plate == "" || strlen($plate) > 20) {
        $errors[] = "Please enter the plate number (up to 20 characters).";
    }
    if (!in_array($type, ["Standard", "VIP"])) {
        $errors[] = "Please choose a bus type.";
    }
    if ($capacity < 1 || $capacity > 60) {
        $errors[] = "The number of seats must be between 1 and 60.";
    }

    // The operator must really be an operator
    if (empty($errors)) {
        $stmt = $conn->prepare("SELECT user_id FROM users WHERE user_id = ? AND role = 'operator'");
        $stmt->bind_param("i", $operator_id);
        $stmt->execute();
        if (!$stmt->get_result()->fetch_assoc()) {
            $errors[] = "Please choose an operator.";
        }
        $stmt->close();
    }

    if (empty($errors)) {
        $conn->begin_transaction();
        try {
            // The bus
            $stmt = $conn->prepare(
                "INSERT INTO buses (operator_id, plate_number, bus_type, capacity)
                 VALUES (?, ?, ?, ?)"
            );
            $stmt->bind_param("issi", $operator_id, $plate, $type, $capacity);
            $stmt->execute();
            $new_bus_id = $conn->insert_id;
            $stmt->close();

            // Its seats: 1, 2, 3 ... up to the capacity
            $stmt = $conn->prepare("INSERT INTO seats (bus_id, seat_number) VALUES (?, ?)");
            $stmt->bind_param("is", $new_bus_id, $seat_number);
            for ($n = 1; $n <= $capacity; $n++) {
                $seat_number = (string) $n;
                $stmt->execute();
            }
            $stmt->close();

            $conn->commit();

            $_SESSION["flash_success"] = "Bus $plate added with $capacity seats.";
            header("Location: buses.php");
            exit;

        } catch (mysqli_sql_exception $e) {
            $conn->rollback();
            if ($e->getCode() == 1062) {
                $errors[] = "A bus with that plate number already exists.";
            } else {
                $errors[] = "Something went wrong. Please try again.";
            }
        }
    }
}

// ---------- 3. Data for the page ----------
$operators = [];
if ($is_admin) {
    $operators = $conn->query("SELECT user_id, full_name FROM users WHERE role = 'operator' ORDER BY full_name")
                      ->fetch_all(MYSQLI_ASSOC);
}

$stmt = $conn->prepare(
    "SELECT bu.bus_id, bu.plate_number, bu.bus_type, bu.capacity, u.full_name AS operator_name,
            (SELECT COUNT(*) FROM trips t WHERE t.bus_id = bu.bus_id) AS trip_count
     FROM buses bu
     JOIN users u ON u.user_id = bu.operator_id
     WHERE (? = 0 OR bu.operator_id = ?)
     ORDER BY bu.plate_number"
);
$stmt->bind_param("ii", $scope_id, $scope_id);
$stmt->execute();
$buses = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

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

$admin_page = "buses";
$page_title = "Manage buses";
require "../includes/header.php";
require "../includes/admin_nav.php";
?>

<h1>Buses</h1>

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
    <h2>Add a bus</h2>
    <div class="form-row">

        <div class="form-group">
            <label for="plate_number">Plate number</label>
            <input class = "option" type="text" id="plate_number" name="plate_number" maxlength="20"
                   value="<?php echo htmlspecialchars($form["plate_number"]); ?>">
        </div>

        <div class="form-group">
            <label for="bus_type">Type</label>
            <select  class = "option" id="bus_type" name="bus_type">
                <option value="Standard" <?php if ($form["bus_type"] == "Standard") { echo "selected"; } ?>>Standard</option>
                <option class = "option" value="VIP" <?php if ($form["bus_type"] == "VIP") { echo "selected"; } ?>>VIP</option>
            </select>
        </div>

        <div class="form-group">
            <label for="capacity">Number of seats</label>
            <input class = "option" type="number" id="capacity" name="capacity" min="1" max="60"
                   value="<?php echo htmlspecialchars($form["capacity"]); ?>">
        </div>

        <?php if ($is_admin) { ?>
            <div class="form-group">
                <label for="operator_id">Operator</label>
                <select class = "option" id="operator_id" name="operator_id">
                    <option value="">Choose an operator</option>
                    <?php foreach ($operators as $op) { ?>
                        <option class = "option" value="<?php echo $op["user_id"]; ?>"
                            <?php if ($form["operator_id"] == $op["user_id"]) { echo "selected"; } ?>>
                            <?php echo htmlspecialchars($op["full_name"]); ?>
                        </option>
                    <?php } ?>
                </select>
            </div>
        <?php } ?>

        <button type="submit" name="add_bus" value="1" class="btn">Add bus</button>
    </div>
    <?php echo csrf_field(); ?>
</form>

<h2>All buses</h2>

<?php if (count($buses) == 0) { ?>
    <div class="card">No buses yet.</div>
<?php } else { ?>
    <div class="table-wrap">
    <table>
        <tr>
            <th>Plate number</th>
            <th>Type</th>
            <th>Seats</th>
            <th>Operator</th>
            <th>Trips</th>
            <th></th>
        </tr>
        <?php foreach ($buses as $bu) { ?>
            <tr>
                <td><?php echo htmlspecialchars($bu["plate_number"]); ?></td>
                <td><?php echo htmlspecialchars($bu["bus_type"]); ?></td>
                <td><?php echo $bu["capacity"]; ?></td>
                <td><?php echo htmlspecialchars($bu["operator_name"]); ?></td>
                <td><?php echo $bu["trip_count"]; ?></td>
                <td>
                    <?php if ($bu["trip_count"] == 0) { ?>
                        <form method="post" onsubmit="return confirm('Delete this bus and its seats?');">
                            <button type="submit" name="delete_bus" value="<?php echo $bu["bus_id"]; ?>"
                                    class="btn btn-danger btn-small">Delete</button>
                                    <?php echo csrf_field(); ?>
                        </form>
                    <?php } ?>
                </td>
            </tr>
        <?php } ?>
    </table>
    </div>
<?php } ?>

<?php require_once "../includes/footer.php"; ?>