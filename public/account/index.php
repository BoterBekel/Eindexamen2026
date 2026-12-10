<?php
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/database.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/auth.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/booking.php";

// the account page is only for logged in users: not logged in, then log in first
// (orderRequireCustomer() lets guests through, because guests may book without an account)
if (!isLoggedIn()) {
    header('Location: /Eindexamen2026/public/login.php');
    exit;
}
orderRequireCustomer('return');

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
                        houses.house_number,
                        (houses.single_beds + 2 * houses.double_beds) AS capacity,
                        houses.pets_allowed,
                        houses.appliances
                        FROM reservations JOIN houses ON reservations.house_id = houses.id WHERE tenant_id = :id AND reservations.status != 'cancelled'
                        ORDER BY reservations.start_date");
$stmt->execute(['id' => $_SESSION['user_id']]);
$reservations = $stmt->fetchAll(PDO::FETCH_ASSOC);

// the status in Dutch, with the color of the label (status classes from beheerder.css)
$statusLabels = [
    'confirmed' => ['Bevestigd', 'status--available'],
    'pending'   => ['In behandeling', 'status--occupied'],
];
?>
<!DOCTYPE html>
<html lang="nl">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mijn account</title>
    <link rel="stylesheet" href="/Eindexamen2026/public/beheerder/beheerder.css">
    <link rel="stylesheet" href="/Eindexamen2026/public/account/account.css">
    <link rel="stylesheet" href="/Eindexamen2026/public/css/stylesheet.css">
</head>

<body class="">
    <?php require_once $_SERVER['DOCUMENT_ROOT'] . '/Eindexamen2026/public/partials/header.php'; ?>
    <main class="account">
        <h1>Mijn account</h1>
        <p class="hint">Hier zie je al je reserveringen bij Vakantiepark Waterland.</p>

        <?php if (empty($reservations)): ?>
            <!-- no reservations yet -->
            <section class="account-card">
                <h2>Nog geen reserveringen</h2>
                <p class="account-empty">Je hebt nog geen huisje gereserveerd.</p>
                <a class="account-button" href="/Eindexamen2026/public/home.php">Zoek een vakantiehuisje</a>
            </section>
        <?php endif; ?>

        <div class="account-list">
            <?php foreach ($reservations as $reservation): ?>
                <?php
                $arrival   = new DateTime($reservation['start_date']);
                $departure = new DateTime($reservation['end_date']);
                $nights    = (int) (new DateTime($arrival->format('Y-m-d')))->diff(new DateTime($departure->format('Y-m-d')))->format('%a');
                $status    = $statusLabels[$reservation['status']] ?? [$reservation['status'], 'status--not-rentable'];
                ?>
                <section class="account-card">
                    <div class="account-card--header">
                        <h2><?= htmlspecialchars(houseTypeName($reservation['type']) . ' ' . $reservation['house_number']) ?></h2>
                        <span class="status <?= $status[1] ?>"><?= htmlspecialchars($status[0]) ?></span>
                    </div>

                    <dl class="account-details">
                        <dt>Reserveringsnummer</dt>
                        <dd><?= htmlspecialchars($reservation['reservation_number']) ?></dd>

                        <dt>Aankomst</dt>
                        <dd><?= htmlspecialchars(formatDate($arrival)) ?>, vanaf <?= $arrival->format('H:i') ?></dd>

                        <dt>Vertrek</dt>
                        <dd><?= htmlspecialchars(formatDate($departure)) ?>, voor <?= $departure->format('H:i') ?></dd>

                        <dt>Aantal nachten</dt>
                        <dd><?= $nights ?></dd>

                        <dt>Geschikt voor</dt>
                        <dd>max. <?= (int) $reservation['capacity'] ?> personen</dd>

                        <dt>Huisdieren</dt>
                        <dd><?= $reservation['pets_allowed'] ? 'Toegestaan' : 'Niet toegestaan' ?></dd>

                        <dt>Voorzieningen</dt>
                        <dd><?= htmlspecialchars($reservation['appliances']) ?></dd>

                        <dt>Voorkeursboeking</dt>
                        <dd><?= $reservation['preference_booking'] ? 'Ja' : 'Nee' ?></dd>

                        <dt>Geboekt op</dt>
                        <dd><?= date('d-m-Y H:i', strtotime($reservation['created_at'])) ?></dd>
                    </dl>

                    <p class="account-price">
                        Totaalprijs
                        <strong><?= htmlspecialchars(formatMoney((float) $reservation['price'])) ?></strong>
                    </p>
                </section>
            <?php endforeach; ?>
        </div>
    </main>
    <?php require_once $_SERVER['DOCUMENT_ROOT'] . '/Eindexamen2026/public/partials/footer.html'; ?>
</body>
