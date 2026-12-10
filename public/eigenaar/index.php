<?php
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/database.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/auth.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/booking.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/mail/mail.php";

requireOwner('return'); // only house owners, others go back to the homepage

// an owner may stay in the own house at most this many nights per year
const OWNER_MAX_NIGHTS_PER_YEAR = 90;

$ownerId = (int) currentUser()['id'];
$errors  = [];
$success = '';

// generate a CSRF token if it doesn't exist already
if (empty($_SESSION['eigenaar_csrf'])) {
    $_SESSION['eigenaar_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['eigenaar_csrf'];

// Helper function to escape output for HTML
function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// count the nights of a stay per year, e.g. [2026 => 3, 2027 => 4] (the departure day is not a night)
function nightsPerYear(DateTime $start, DateTime $end): array
{
    $nights = [];
    $day    = clone $start;
    while ($day < $end) {
        $year = (int) $day->format('Y');
        $nights[$year] = ($nights[$year] ?? 0) + 1;
        $day->modify('+1 day');
    }
    return $nights;
}

// the nights the owner already uses the own house, per year
function ownerNightsPerYear(PDO $pdo, int $houseId, int $ownerId): array
{
    $statement = $pdo->prepare(
        "SELECT start_date, end_date FROM reservations
         WHERE house_id = ? AND tenant_id = ? AND status <> 'cancelled'"
    );
    $statement->execute([$houseId, $ownerId]);

    $total = [];
    foreach ($statement->fetchAll() as $stay) {
        $nights = nightsPerYear(
            new DateTime(substr($stay['start_date'], 0, 10)),
            new DateTime(substr($stay['end_date'], 0, 10))
        );
        foreach ($nights as $year => $count) {
            $total[$year] = ($total[$year] ?? 0) + $count;
        }
    }
    return $total;
}

// ---------------------------------------------------------------------------
// The house(s) of this owner
// ---------------------------------------------------------------------------

// only houses of the logged in owner, so an owner can never see another house
$statement = $pdo->prepare('SELECT * FROM Houses WHERE owner_id = ? ORDER BY type, house_number');
$statement->execute([$ownerId]);
$houses = $statement->fetchAll();

// the chosen house (when an owner has more than one house), otherwise the first one
$house   = $houses[0] ?? null;
$houseId = filter_input(INPUT_GET, 'huis', FILTER_VALIDATE_INT);
foreach ($houses as $ownHouse) {
    if ((int) $ownHouse['id'] === $houseId) {
        $house = $ownHouse;
    }
}

// ---------------------------------------------------------------------------
// Forms: change the house, reserve the own house
// ---------------------------------------------------------------------------

if ($house !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        $errors[] = 'De beveiligingstoken is ongeldig. Vernieuw de pagina en probeer opnieuw.';
    } elseif ($action === 'update_house') {
        // --- change description, pets and beds ---
        $description = trim($_POST['description'] ?? '');
        $petsAllowed = isset($_POST['pets_allowed']) ? 1 : 0;
        $singleBeds  = filter_input(INPUT_POST, 'single_beds', FILTER_VALIDATE_INT);
        $doubleBeds  = filter_input(INPUT_POST, 'double_beds', FILTER_VALIDATE_INT);

        if ($description === '' || strlen($description) > 2000) {
            $errors[] = 'Vul een beschrijving in van maximaal 2000 tekens.';
        }
        if ($singleBeds === false || $singleBeds === null || $singleBeds < 0 || $singleBeds > 10) {
            $errors[] = 'Vul een aantal eenpersoonsbedden in tussen 0 en 10.';
        }
        if ($doubleBeds === false || $doubleBeds === null || $doubleBeds < 0 || $doubleBeds > 10) {
            $errors[] = 'Vul een aantal tweepersoonsbedden in tussen 0 en 10.';
        }

        if (empty($errors)) {
            $statement = $pdo->prepare(
                'UPDATE Houses SET description = ?, pets_allowed = ?, single_beds = ?, double_beds = ?
                 WHERE id = ? AND owner_id = ?'
            );
            $statement->execute([$description, $petsAllowed, $singleBeds, $doubleBeds, $house['id'], $ownerId]);
            $success = 'Je huisje is bijgewerkt.';

            // show the new values
            $house['description']  = $description;
            $house['pets_allowed'] = $petsAllowed;
            $house['single_beds']  = $singleBeds;
            $house['double_beds']  = $doubleBeds;
        }
    } elseif ($action === 'reserve') {
        // --- reserve the own house: every day is allowed, only the cleaning costs are paid ---
        $arrival   = DateTime::createFromFormat('!Y-m-d', $_POST['arrival'] ?? '');
        $departure = DateTime::createFromFormat('!Y-m-d', $_POST['departure'] ?? '');

        if (!$arrival || !$departure) {
            $errors[] = 'Vul een geldige aankomst- en vertrekdatum in.';
        } elseif ($arrival < new DateTime('today')) {
            $errors[] = 'De aankomstdatum mag niet in het verleden liggen.';
        } elseif ($departure <= $arrival) {
            $errors[] = 'De vertrekdatum moet na de aankomstdatum liggen.';
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();

                // lock the house so nobody can book it at the same time
                $statement = $pdo->prepare('SELECT id FROM Houses WHERE id = ? FOR UPDATE');
                $statement->execute([$house['id']]);

                // the house must be free: no other reservation in this period
                // (on a changeover day one guest leaves and the other arrives, that is allowed)
                $statement = $pdo->prepare(
                    "SELECT COUNT(*) FROM reservations
                     WHERE house_id = ? AND status <> 'cancelled'
                       AND DATE(start_date) < ? AND DATE(end_date) > ?"
                );
                $statement->execute([$house['id'], $departure->format('Y-m-d'), $arrival->format('Y-m-d')]);
                if ((int) $statement->fetchColumn() > 0) {
                    throw new RuntimeException('Je huisje is in (een deel van) deze periode al gereserveerd.');
                }

                // at most 90 nights per year for the owner
                $usedNights = ownerNightsPerYear($pdo, (int) $house['id'], $ownerId);
                foreach (nightsPerYear($arrival, $departure) as $year => $nights) {
                    $used = $usedNights[$year] ?? 0;
                    if ($used + $nights > OWNER_MAX_NIGHTS_PER_YEAR) {
                        throw new RuntimeException(
                            'Je mag maximaal ' . OWNER_MAX_NIGHTS_PER_YEAR . ' nachten per jaar in je eigen huisje verblijven. '
                            . 'In ' . $year . ' heb je er al ' . $used . ' en dit verblijf telt er ' . $nights . ' in ' . $year . '.'
                        );
                    }
                }

                // a normal reservation for the owner, without rent: only the cleaning costs
                $price             = CLEANING_PRICES[$house['type']];
                $reservationNumber = createReservationNumber($pdo);

                $statement = $pdo->prepare(
                    "INSERT INTO reservations
                        (tenant_id, house_id, start_date, end_date, price, reservation_number, preference_booking, status)
                     VALUES (?, ?, ?, ?, ?, ?, 0, 'confirmed')"
                );
                $statement->execute([
                    $ownerId,
                    $house['id'],
                    $arrival->format('Y-m-d') . ' 14:00:00',
                    $departure->format('Y-m-d') . ' 10:00:00',
                    $price,
                    $reservationNumber,
                ]);

                $pdo->commit();
                $success = 'Je verblijf van ' . formatDate($arrival) . ' t/m ' . formatDate($departure)
                    . ' is gereserveerd (' . $reservationNumber . '). Je betaalt alleen de schoonmaakkosten: '
                    . formatMoney($price) . '.';

                // send a confirmation email to the owner (the stay is already saved, also when this fails)
                $statement = $pdo->prepare('SELECT name, email FROM users WHERE id = ?');
                $statement->execute([$ownerId]);
                $owner = $statement->fetch();

                $mailSent = sendOwnerStayConfirmation([
                    'email'              => $owner['email'],
                    'name'               => $owner['name'],
                    'house'              => houseTypeName($house['type']) . ' ' . $house['house_number'],
                    'period'             => formatDate($arrival) . ' t/m ' . formatDate($departure)
                        . ' (' . array_sum(nightsPerYear($arrival, $departure)) . ' nachten)',
                    'cleaning'           => formatMoney($price),
                    'reservation_number' => $reservationNumber,
                ]);

                $success .= $mailSent
                    ? ' We hebben een bevestiging gestuurd naar ' . $owner['email'] . '.'
                    : ' De bevestigingsmail kon niet worden verstuurd.';
            } catch (RuntimeException $exception) {
                $pdo->rollBack();
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = 'Er ging iets mis bij het opslaan van je verblijf.';
            }
        }
    }
}

// ---------------------------------------------------------------------------
// Data for the overview (no personal data of guests!)
// ---------------------------------------------------------------------------

$revenueRows   = [];
$totalRevenue  = 0;
$periods       = [];
$usedNights    = [];

// period for the revenue, default: this year
$revenueFrom = DateTime::createFromFormat('!Y-m-d', $_GET['van'] ?? '') ?: new DateTime(date('Y') . '-01-01');
$revenueTo   = DateTime::createFromFormat('!Y-m-d', $_GET['tot'] ?? '') ?: new DateTime(date('Y') . '-12-31');
if ($revenueTo < $revenueFrom) {
    $errors[] = 'De einddatum van de omzet moet na de begindatum liggen.';
}

if ($house !== null) {
    // revenue: reservations of guests (not the own stays of the owner, not cancelled), only dates and price
    $statement = $pdo->prepare(
        "SELECT start_date, end_date, price FROM reservations
         WHERE house_id = ? AND tenant_id <> ? AND status <> 'cancelled'
           AND DATE(start_date) >= ? AND DATE(start_date) <= ?
         ORDER BY start_date"
    );
    $statement->execute([$house['id'], $ownerId, $revenueFrom->format('Y-m-d'), $revenueTo->format('Y-m-d')]);
    $revenueRows  = $statement->fetchAll();
    $totalRevenue = array_sum(array_column($revenueRows, 'price'));

    // current and coming periods: only the dates and if it is the own stay of the owner
    $statement = $pdo->prepare(
        "SELECT start_date, end_date, (tenant_id = ?) AS own_use FROM reservations
         WHERE house_id = ? AND status <> 'cancelled' AND end_date >= NOW()
         ORDER BY start_date"
    );
    $statement->execute([$ownerId, $house['id']]);
    $periods = $statement->fetchAll();

    $usedNights = ownerNightsPerYear($pdo, (int) $house['id'], $ownerId);
}

// number of nights between two database dates
function countNights(string $start, string $end): int
{
    return (int) (new DateTime(substr($start, 0, 10)))->diff(new DateTime(substr($end, 0, 10)))->format('%a');
}

$thisYear = (int) date('Y');

// ---------------------------------------------------------------------------
// Agenda: one month in a grid, from the current month to the coming months
// ---------------------------------------------------------------------------

$monthNames   = [1 => 'januari', 'februari', 'maart', 'april', 'mei', 'juni', 'juli',
                      'augustus', 'september', 'oktober', 'november', 'december'];
$currentMonth = new DateTime('first day of this month 00:00');

// the month to show (?maand=2027-01), never before the current month
$calendarMonth = DateTime::createFromFormat('!Y-m', $_GET['maand'] ?? '') ?: clone $currentMonth;
if ($calendarMonth < $currentMonth) {
    $calendarMonth = clone $currentMonth;
}
$calendarEnd   = (clone $calendarMonth)->modify('first day of next month');
$previousMonth = (clone $calendarMonth)->modify('-1 month');
$nextMonth     = (clone $calendarMonth)->modify('+1 month');

// every day of the month: is the night rented, the own stay of the owner or free,
// and does a guest arrive or leave that day
$calendarDays = [];
if ($house !== null) {
    $statement = $pdo->prepare(
        "SELECT DATE(start_date) AS start_day, DATE(end_date) AS end_day, (tenant_id = ?) AS own_use
         FROM reservations
         WHERE house_id = ? AND status <> 'cancelled'
           AND DATE(start_date) < ? AND DATE(end_date) >= ?"
    );
    $statement->execute([$ownerId, $house['id'], $calendarEnd->format('Y-m-d'), $calendarMonth->format('Y-m-d')]);
    $monthReservations = $statement->fetchAll();

    $today = new DateTime('today');
    for ($day = clone $calendarMonth; $day < $calendarEnd; $day->modify('+1 day')) {
        $date = $day->format('Y-m-d');
        $info = ['date' => clone $day, 'status' => 'free', 'arrival' => false, 'departure' => false, 'past' => $day < $today];

        foreach ($monthReservations as $reservation) {
            // the night of this day is taken (the departure day itself is free again from 14:00)
            if ($reservation['start_day'] <= $date && $date < $reservation['end_day']) {
                $info['status'] = $reservation['own_use'] ? 'own' : 'rented';
            }
            if ($reservation['start_day'] === $date) {
                $info['arrival'] = true;
            }
            if ($reservation['end_day'] === $date) {
                $info['departure'] = true;
            }
        }
        $calendarDays[] = $info;
    }
}

// link to another month of the agenda
function agendaUrl(array $house, DateTime $month): string
{
    return '?huis=' . $house['id'] . '&maand=' . $month->format('Y-m') . '#periodes';
}
?>

<!DOCTYPE html>
<html lang="nl">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mijn huisje</title>
    <link rel="stylesheet" href="/Eindexamen2026/public/beheerder/beheerder.css">
    <link rel="stylesheet" href="/Eindexamen2026/public/css/stylesheet.css">
    <link rel="stylesheet" href="/Eindexamen2026/public/eigenaar/eigenaar.css">
</head>

<body class="body">
    <?php require_once $_SERVER['DOCUMENT_ROOT'] . '/Eindexamen2026/public/partials/header.php'; ?>
    <main class="beheerder">
        <?php if ($house === null): ?>
            <h1>Mijn huisje</h1>
            <p>Er is nog geen huisje aan je account gekoppeld. Neem contact op met het park.</p>
        <?php else: ?>
            <h1>Mijn huisje: <?= h(houseTypeName($house['type'])) ?> <?= h($house['house_number']) ?></h1>

            <?php if (count($houses) > 1): ?>
                <!-- an owner with more than one house chooses the house here -->
                <nav class="tabs owner--houses" aria-label="Mijn huisjes">
                    <?php foreach ($houses as $ownHouse): ?>
                        <a href="?huis=<?= h($ownHouse['id']) ?>" class="<?= (int) $ownHouse['id'] === (int) $house['id'] ? 'active' : '' ?>">
                            <?= h(houseTypeName($ownHouse['type'])) ?> <?= h($ownHouse['house_number']) ?>
                        </a>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="notice"><?= h($success) ?></div>
            <?php endif; ?>
            <?php if ($errors): ?>
                <div class="errors">
                    <?php foreach ($errors as $error): ?>
                        <p><?= h($error) ?></p>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <nav class="tabs" aria-label="Mijn huisje secties">
                <a href="#omzet">Omzet</a>
                <a href="#periodes">Verhuurde periodes</a>
                <a href="#aanpassen">Huisje aanpassen</a>
                <a href="#reserveren">Zelf verblijven</a>
            </nav>

            <!-- revenue -->
            <section id="omzet">
                <h2>Omzet</h2>
                <form class="reservation-form" method="get" action="#omzet">
                    <input type="hidden" name="huis" value="<?= h($house['id']) ?>">
                    <label>Van
                        <input type="date" name="van" value="<?= h($revenueFrom->format('Y-m-d')) ?>" required>
                    </label>
                    <label>Tot en met
                        <input type="date" name="tot" value="<?= h($revenueTo->format('Y-m-d')) ?>" required>
                    </label>
                    <button type="submit">Toon omzet</button>
                </form>

                <p class="total">
                    Omzet van <?= h(formatDate($revenueFrom)) ?> t/m <?= h(formatDate($revenueTo)) ?>:
                    <strong><?= h(formatMoney((float) $totalRevenue)) ?></strong>
                </p>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Aankomst</th>
                                <th>Vertrek</th>
                                <th>Nachten</th>
                                <th>Bedrag</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($revenueRows)): ?>
                                <tr>
                                    <td colspan="4">Geen verhuur in deze periode.</td>
                                </tr>
                            <?php endif; ?>
                            <?php foreach ($revenueRows as $row): ?>
                                <tr>
                                    <td><?= h(date('d-m-Y', strtotime($row['start_date']))) ?></td>
                                    <td><?= h(date('d-m-Y', strtotime($row['end_date']))) ?></td>
                                    <td><?= h(countNights($row['start_date'], $row['end_date'])) ?></td>
                                    <td><?= h(formatMoney((float) $row['price'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- rented periods (only dates, no personal data of guests) -->
            <section id="periodes">
                <h2>Verhuurde periodes</h2>

                <!-- agenda: one month in a grid -->
                <div class="agenda">
                    <div class="agenda--header">
                        <?php if ($calendarMonth > $currentMonth): ?>
                            <a class="agenda--nav" href="<?= h(agendaUrl($house, $previousMonth)) ?>">&lsaquo; <?= h($monthNames[(int) $previousMonth->format('n')]) ?></a>
                        <?php else: ?>
                            <span class="agenda--nav agenda--nav-disabled">&lsaquo; <?= h($monthNames[(int) $previousMonth->format('n')]) ?></span>
                        <?php endif; ?>

                        <h3><?= h($monthNames[(int) $calendarMonth->format('n')] . ' ' . $calendarMonth->format('Y')) ?></h3>

                        <a class="agenda--nav" href="<?= h(agendaUrl($house, $nextMonth)) ?>"><?= h($monthNames[(int) $nextMonth->format('n')]) ?> &rsaquo;</a>
                    </div>

                    <div class="agenda--grid">
                        <?php foreach (['ma', 'di', 'wo', 'do', 'vr', 'za', 'zo'] as $weekday): ?>
                            <div class="agenda--weekday"><?= $weekday ?></div>
                        <?php endforeach; ?>

                        <!-- empty cells before the first day (monday is the first column) -->
                        <?php for ($i = 1; $i < (int) $calendarMonth->format('N'); $i++): ?>
                            <div class="agenda--empty"></div>
                        <?php endfor; ?>

                        <?php foreach ($calendarDays as $day): ?>
                            <?php
                            $labels = ['free' => 'Vrij', 'rented' => 'Verhuurd', 'own' => 'Eigen gebruik'];
                            $events = [];
                            if ($day['departure']) {
                                $events[] = 'Vertrek 10:00';
                            }
                            if ($day['arrival']) {
                                $events[] = 'Aankomst 14:00';
                            }
                            ?>
                            <div class="agenda--day agenda--<?= $day['status'] ?><?= $day['past'] ? ' agenda--past' : '' ?>"
                                title="<?= h(formatDate($day['date']) . ': ' . $labels[$day['status']] . ($events ? ' (' . implode(', ', $events) . ')' : '')) ?>">
                                <span class="agenda--number"><?= $day['date']->format('j') ?></span>
                                <?php foreach ($events as $event): ?>
                                    <span class="agenda--event"><?= h($event) ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="agenda--legend">
                        <span><i class="agenda--free"></i> Vrij</span>
                        <span><i class="agenda--rented"></i> Verhuurd</span>
                        <span><i class="agenda--own"></i> Eigen gebruik</span>
                        <span><i class="agenda--past"></i> Voorbij</span>
                    </div>
                </div>

                <p class="hint">Lopende en komende periodes. Buiten deze periodes is je huisje vrij voor eigen gebruik.</p>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Aankomst</th>
                                <th>Vertrek</th>
                                <th>Nachten</th>
                                <th>Soort</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($periods)): ?>
                                <tr>
                                    <td colspan="4">Je huisje is de komende tijd nog niet verhuurd.</td>
                                </tr>
                            <?php endif; ?>
                            <?php foreach ($periods as $period): ?>
                                <tr>
                                    <td><?= h(date('d-m-Y H:i', strtotime($period['start_date']))) ?></td>
                                    <td><?= h(date('d-m-Y H:i', strtotime($period['end_date']))) ?></td>
                                    <td><?= h(countNights($period['start_date'], $period['end_date'])) ?></td>
                                    <td>
                                        <?php if ($period['own_use']): ?>
                                            <span class="status status--own">Eigen gebruik</span>
                                        <?php else: ?>
                                            <span class="status status--occupied">Verhuurd</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- change the house -->
            <section id="aanpassen">
                <h2>Huisje aanpassen</h2>
                <form class="reservation-form" method="post" action="?huis=<?= h($house['id']) ?>#aanpassen">
                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                    <input type="hidden" name="action" value="update_house">

                    <label class="owner--full">Beschrijving
                        <textarea name="description" rows="5" maxlength="2000" required><?= h($house['description']) ?></textarea>
                    </label>
                    <label>Eenpersoonsbedden
                        <input type="number" name="single_beds" min="0" max="10" value="<?= h($house['single_beds']) ?>" required>
                    </label>
                    <label>Tweepersoonsbedden
                        <input type="number" name="double_beds" min="0" max="10" value="<?= h($house['double_beds']) ?>" required>
                    </label>
                    <label class="checkbox">
                        <input type="checkbox" name="pets_allowed" <?= $house['pets_allowed'] ? 'checked' : '' ?>>
                        Huisdieren toegestaan
                    </label>
                    <button type="submit">Opslaan</button>
                </form>
            </section>

            <!-- reserve the own house -->
            <section id="reserveren">
                <h2>Zelf verblijven in je huisje</h2>
                <p class="hint">
                    Je kunt op elke dag aankomen en vertrekken, zolang je huisje in die periode vrij is.
                    Je betaalt geen huur, alleen de schoonmaakkosten (<?= h(formatMoney(CLEANING_PRICES[$house['type']])) ?>).
                    Je mag maximaal <?= OWNER_MAX_NIGHTS_PER_YEAR ?> nachten per jaar zelf in je huisje verblijven.
                </p>
                <p class="owner--nights">
                    Eigen gebruik in <?= $thisYear ?>: <strong><?= h($usedNights[$thisYear] ?? 0) ?> van de <?= OWNER_MAX_NIGHTS_PER_YEAR ?> nachten</strong>
                    &nbsp;|&nbsp; in <?= $thisYear + 1 ?>: <strong><?= h($usedNights[$thisYear + 1] ?? 0) ?> van de <?= OWNER_MAX_NIGHTS_PER_YEAR ?> nachten</strong>
                </p>
                <form class="reservation-form" method="post" action="?huis=<?= h($house['id']) ?>#reserveren">
                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                    <input type="hidden" name="action" value="reserve">
                    <label>Aankomst
                        <input type="date" name="arrival" min="<?= h(date('Y-m-d')) ?>" required>
                    </label>
                    <label>Vertrek
                        <input type="date" name="departure" min="<?= h(date('Y-m-d', strtotime('+1 day'))) ?>" required>
                    </label>
                    <button type="submit">Reserveren</button>
                </form>
            </section>
        <?php endif; ?>
    </main>
    <?php require_once $_SERVER['DOCUMENT_ROOT'] . '/Eindexamen2026/public/partials/footer.html'; ?>
</body>

</html>
