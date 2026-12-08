<?php
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/database.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/auth.php";

requireAdmin('return'); // Redirect to homepage if not an admin

$stmt = $pdo->prepare("SELECT * FROM `reservations`");
$stmt->execute();
$reservations = $stmt->fetchAll(PDO::FETCH_ASSOC);


?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Beheerder</title>

    <link rel="stylesheet" type="text/css" href="/Eindexamen2026/public/css/stylesheet.css">
</head>

<body>
    <?php require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/public/partials/header.php"; ?>
    <main>
        <h1>Beheerder</h1>
        <?php
        foreach ($reservations as $reservation) {
            echo "------------------------------<br>";
            echo "Reservation ID: " . htmlspecialchars($reservation['id']) . "<br>";
            echo "Customer ID: " . htmlspecialchars($reservation['tenant_id']) . "<br>";
            echo "House ID: " . htmlspecialchars($reservation['house_id']) . "<br>";
            echo "Start Date: " . htmlspecialchars($reservation['start_date']) . "<br>";
            echo "End Date: " . htmlspecialchars($reservation['end_date']) . "<br>";
            echo "price: " . htmlspecialchars($reservation['price']) . "<br>";
            echo "Reservation Number: " . htmlspecialchars($reservation['reservation_number']) . "<br>";
            echo "Preference Booking: " . htmlspecialchars($reservation['preference_booking']) . "<br>";
            echo "Created At: " . htmlspecialchars($reservation['created_at']) . "<br>";
        }
        echo "------------------------------<br>";
        ?>
    </main>
    <?php require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/public/partials/footer.html"; ?>
</body>

</html>