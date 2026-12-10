<?php
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/database.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/auth.php";
orderRequireCustomer();

$stmt = $pdo->prepare("SELECT 
                        reservations.start_date, 
                        reservations.end_date, 
                        reservations.house_id, 
                        reservations.price, 
                        reservations.status, 
                        reservations.preference_booking, 
                        reservations.reservation_number, 
                        reservations.created_at,
                        houses.type,
                        (houses.single_beds + 2 * houses.double_beds) AS capacity,
                        houses.pets_allowed,
                        houses.appliances
                        FROM reservations JOIN houses ON reservations.house_id = houses.id WHERE tenant_id = :id AND reservations.status != 'cancelled'");
$stmt->execute(['id' => $_SESSION['user_id']]);
$reservations = $stmt->fetchAll(PDO::FETCH_ASSOC);


?>
<!DOCTYPE html>
<html lang="nl">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Parkbeheer</title>
    <link rel="stylesheet" href="/Eindexamen2026/public/beheerder/beheerder.css">
    <link rel="stylesheet" href="/Eindexamen2026/public/account/account.css">
    <link rel="stylesheet" href="/Eindexamen2026/public/css/stylesheet.css">
</head>

<body class="">
    <?php require_once $_SERVER['DOCUMENT_ROOT'] . '/Eindexamen2026/public/partials/header.php'; ?>
    <main class="account">
        <?php
        foreach ($reservations as $reservation) {
            echo "<section class='account-card'>";
            echo "<h2>Reservatie Details voor " . $reservation['reservation_number'] . "</h2>";
            echo "<p>" . date('d-m-Y', strtotime($reservation['start_date'])) . " tot " . date('d-m-Y', strtotime($reservation['end_date'])) . "</p>";
            echo "<br>";
            if ($reservation['type'] == 'T') {
                echo "<p>Blokhut</p>";
            } elseif ($reservation['type'] == 'W') {
                echo "<p>Steen Huis</p>";
            } else {
                echo "<p>Onbekend huis type, neem contact op met Waterland.</p>";
            }
            echo "<p>Price: €" . $reservation['price'] . "</p>";
            echo "<p>Capacity: " . $reservation['capacity'] . " personen</p>";
            if ($reservation['pets_allowed'] == 1) {
                echo "<p>Huisdieren toegestaan.</p>";
            } else {
                echo "<p>Huisdieren niet toegestaan.</p>";
            }
            echo "<p>Appliances: " . $reservation['appliances'] . "</p>";
            echo "<br>";
            echo "<p>Status: " . $reservation['status'] . "</p>";
            if ($reservation['preference_booking'] === 1) {
                echo "<p>Voorkeur Booking: Ja</p>";
            } else {
                echo "<p>Voorkeur Booking: Nee</p>";
            }
            echo "<p>Reservation Number: " . $reservation['reservation_number'] . "</p>";
            echo "<br>";
            echo "<p>Gereserveerd op: " . date('d-m-Y H:i', strtotime($reservation['created_at'])) . "</p>";
            echo "</section>";
        }
        ?>

    </main>
    <?php require_once $_SERVER['DOCUMENT_ROOT'] . '/Eindexamen2026/public/partials/footer.html'; ?>
</body>