<?php
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/database.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/auth.php";

requireAdmin('return'); // check if user is logged in and is an admin, otherwise redirect to homepage

// Security headers i got online lol
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');

// generate a CSRF token if it doesn't exist already
if (empty($_SESSION['beheerder_csrf'])) {
    $_SESSION['beheerder_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['beheerder_csrf'];
$errors = [];
$success = '';

// Helper function to escape output for HTML
function h(string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// ---------------------------------------------------------------------------
// Make an account an owner and link houses to it
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'make_owner') {
    $ownerErrors   = [];
    $ownerUserId   = filter_input(INPUT_POST, 'owner_user_id', FILTER_VALIDATE_INT);
    $ownerHouseIds = array_map('intval', (array) ($_POST['owner_house_ids'] ?? []));

    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        $ownerErrors[] = 'De beveiligingstoken is ongeldig. Vernieuw de pagina en probeer opnieuw.';
    }

    // the account must exist and may not be an admin (an admin would lose access to this page)
    $ownerUserCheck = $pdo->prepare('SELECT id, name, role FROM users WHERE id = ?');
    $ownerUserCheck->execute([$ownerUserId ?: 0]);
    $ownerUser = $ownerUserCheck->fetch();
    if (!$ownerUser) {
        $ownerErrors[] = 'Kies een account.';
    } elseif ($ownerUser['role'] === 'admin') {
        $ownerErrors[] = 'Een beheerder kan geen eigenaar worden gemaakt.';
    }

    // all chosen houses must exist
    if ($ownerHouseIds) {
        $ownerPlaceholders = implode(',', array_fill(0, count($ownerHouseIds), '?'));
        $ownerHouseCheck = $pdo->prepare("SELECT COUNT(*) FROM Houses WHERE id IN ($ownerPlaceholders)");
        $ownerHouseCheck->execute($ownerHouseIds);
        if ((int) $ownerHouseCheck->fetchColumn() !== count(array_unique($ownerHouseIds))) {
            $ownerErrors[] = 'Een van de gekozen huisjes bestaat niet.';
        }
    }

    if (!$ownerErrors) {
        try {
            $pdo->beginTransaction();

            $ownerRoleUpdate = $pdo->prepare("UPDATE users SET role = 'owner' WHERE id = ?");
            $ownerRoleUpdate->execute([$ownerUser['id']]);

            if ($ownerHouseIds) {
                $ownerHouseUpdate = $pdo->prepare("UPDATE Houses SET owner_id = ? WHERE id IN ($ownerPlaceholders)");
                $ownerHouseUpdate->execute(array_merge([$ownerUser['id']], $ownerHouseIds));
            }

            $pdo->commit();
            $_SESSION['owner_flash'] = ['success' => $ownerUser['name'] . ' is nu eigenaar'
                . ($ownerHouseIds ? ' van ' . count($ownerHouseIds) . ' huisje(s).' : '.')];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $ownerErrors[] = 'Opslaan is mislukt.';
        }
    }

    if ($ownerErrors) {
        $_SESSION['owner_flash'] = ['errors' => $ownerErrors];
    }

    // back to the page (without POST), so the reservation form below doesn't handle this request
    header('Location: index.php#eigenaren');
    exit;
}

// message of the owner form after the redirect
$ownerFlash = $_SESSION['owner_flash'] ?? [];
unset($_SESSION['owner_flash']);

// Handle form submission for creating or updating reservations
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        $errors[] = 'De beveiligingstoken is ongeldig. Vernieuw de pagina en probeer opnieuw.';
    } else {
        // Sanitize and validate input
        $action = $_POST['action'] ?? '';
        $tenantId = filter_input(INPUT_POST, 'tenant_id', FILTER_VALIDATE_INT);
        $houseId = filter_input(INPUT_POST, 'house_id', FILTER_VALIDATE_INT);
        $startDate = trim($_POST['start_date'] ?? '');
        $endDate = trim($_POST['end_date'] ?? '');
        $price = filter_input(INPUT_POST, 'price', FILTER_VALIDATE_FLOAT);
        $reservationNumber = trim($_POST['reservation_number'] ?? '');
        $preference = isset($_POST['preference_booking']) ? 1 : 0;

        if (!$tenantId || !$houseId) {
            $errors[] = 'Kies een gast en een huis.';
        }
        if (
            // check if the date format is valid (YYYY-MM-DD HH:MM)
            !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $startDate) ||
            !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $endDate)
        ) {
            $errors[] = 'Voer geldige aankomst- en vertrekdatums in.';
        } else {
            $startDate = str_replace('T', ' ', $startDate) . ':00';
            $endDate = str_replace('T', ' ', $endDate) . ':00';
            if (strtotime($endDate) <= strtotime($startDate)) {
                $errors[] = 'De vertrekdatum moet na de aankomstdatum liggen.';
            }
        }
        if ($price === false || $price < 0) {
            $errors[] = 'Voer een geldige prijs in.';
        }
        if ($reservationNumber === '' || strlen($reservationNumber) > 20) {
            $errors[] = 'Voer een reserveringsnummer van maximaal 20 tekens in.';
        }

        if (!$errors) {
            try {
                // Check if tenant id and house id exist and if the house is rentable
                $tenantCheck = $pdo->prepare('SELECT id FROM users WHERE id = ?');
                $tenantCheck->execute([$tenantId]);
                $houseCheck = $pdo->prepare('SELECT id, is_rentable FROM Houses WHERE id = ?');
                $houseCheck->execute([$houseId]);
                $house = $houseCheck->fetch();

                if (!$tenantCheck->fetch()) {
                    $errors[] = 'De geselecteerde gast bestaat niet.';
                } elseif (!$house) {
                    $errors[] = 'Het geselecteerde huis bestaat niet.';
                } elseif (!$house['is_rentable']) {
                    $errors[] = 'Dit huis is niet verhuurbaar.';
                } else {
                    // Check for overlapping reservations by checking if the start date of the new reservation 
                    // is before the end date of an existing reservation and the end date of the new reservation 
                    // is after the start date of an existing reservation for the same house.

                    // prepare check
                    $reservationId = filter_input(INPUT_POST, 'reservation_id', FILTER_VALIDATE_INT);
                    $overlapSql =
                        'SELECT id FROM reservations
                         WHERE house_id = ? AND start_date < ? AND end_date > ?';
                    $overlapParams = [$houseId, $endDate, $startDate];
                    if ($action === 'update' && $reservationId) {
                        $overlapSql .= ' AND id <> ?';
                        $overlapParams[] = $reservationId;
                    }
                    // send check to database
                    $overlap = $pdo->prepare($overlapSql);
                    $overlap->execute($overlapParams);
                    if ($overlap->fetch()) {
                        $errors[] = 'Dit huis is al gereserveerd in deze periode.';
                    } else {
                        if ($action === 'create') {
                            $stmt = $pdo->prepare(
                                'INSERT INTO reservations
                                 (tenant_id, house_id, start_date, end_date, price, reservation_number, preference_booking)
                                 VALUES (?, ?, ?, ?, ?, ?, ?)'
                            );
                            $stmt->execute([$tenantId, $houseId, $startDate, $endDate, $price, $reservationNumber, $preference]);
                            $success = 'Reservering aangemaakt.';
                        } elseif ($action === 'update' && $reservationId) {
                            $stmt = $pdo->prepare(
                                'UPDATE reservations
                                 SET tenant_id = ?, house_id = ?, start_date = ?, end_date = ?, price = ?,
                                     reservation_number = ?, preference_booking = ?
                                 WHERE id = ?'
                            );
                            $stmt->execute([$tenantId, $houseId, $startDate, $endDate, $price, $reservationNumber, $preference, $reservationId]);
                            $success = 'Reservering gewijzigd.';
                        } else {
                            $errors[] = 'Onbekende actie.';
                        }
                    }
                }
            } catch (PDOException $e) {
                $errors[] = 'Opslaan is mislukt.' . $e->getMessage();
            }
        }
    }
}

// Fetch data for display
$houses = $pdo->query(
    'SELECT id, type, house_number, is_rentable, cleaning_prices
     FROM Houses ORDER BY type, house_number'
)->fetchAll();

// homeowners appearing in this list IS INTENTIONAL, DONT BOTHER ME ABOUT IT AAAAAAAAA
$customers = $pdo->query(
    "SELECT id, name, email FROM users WHERE role != 'admin' ORDER BY name"
)->fetchAll();

$reservations = $pdo->query(
    'SELECT r.*, u.name AS guest_name, u.email AS guest_email,
            h.type, h.house_number
     FROM reservations r
     JOIN users u ON u.id = r.tenant_id
     JOIN Houses h ON h.id = r.house_id
     ORDER BY r.start_date DESC'
)->fetchAll();

// coalesce is used to return 0 if there are no reservations for a house
// sum just adds up the prices of all reservations for that specific house
$revenuePerHouse = $pdo->query(
    'SELECT h.id, h.type, h.house_number,
            COALESCE(SUM(r.price), 0) AS revenue,
            h.cleaning_prices AS cleaning_cost
     FROM Houses h
     LEFT JOIN reservations r ON r.house_id = h.id
     WHERE EXTRACT(YEAR FROM start_date) = EXTRACT(YEAR FROM CURRENT_DATE)
     GROUP BY h.id, h.type, h.house_number, h.cleaning_prices
     ORDER BY h.type, h.house_number'
)->fetchAll();

$totalRevenue = $pdo->query(
    "SELECT COALESCE(SUM(price), 0) AS total 
     FROM reservations 
     WHERE EXTRACT(YEAR FROM start_date) = EXTRACT(YEAR FROM CURRENT_DATE)"
)->fetchColumn();
$totalCosts = $pdo->query('SELECT COALESCE(SUM(cleaning_prices), 0) AS total FROM Houses')->fetchColumn();

// fetch all reservations that are currently active or will be active in the future, 
// along with the house and guest information
$availability = $pdo->query(
    'SELECT r.id, r.start_date, r.end_date, r.reservation_number,
            h.id AS house_id, h.type, h.house_number, h.is_rentable,
            u.name AS guest_name
     FROM reservations r
     JOIN Houses h ON h.id = r.house_id
     JOIN users u ON u.id = r.tenant_id
     WHERE r.end_date >= NOW()
     ORDER BY r.start_date'
)->fetchAll();


// sorts the availability by house number or by availability status
// by giving the houses a score between 0 and 2, where 0 is available, 1 is occupied, and 2 is not rentable
// might be really bad code idfk it just works leave me alone
$availabilitySort = $_GET['availability_sort'] ?? 'house';
if (!in_array($availabilitySort, ['house', 'availability'], true)) {
    $availabilitySort = 'house';
}

$availabilityRows = [];
$now = time();
foreach ($houses as $house) {
    $occupied = null;
    $nextPeriod = null;
    foreach ($availability as $period) {
        // skip periods that don't belong to the current house
        // then check if the current period is occupied or if it's the next upcoming period
        if ((int) $period['house_id'] !== (int) $house['id']) {
            continue;
        }
        $start = strtotime($period['start_date']);
        $end = strtotime($period['end_date']);
        if ($start <= $now && $end >= $now) {
            $occupied = $period;
        }
        if ($start > $now && $nextPeriod === null) {
            $nextPeriod = $period;
        }
    }

    if (!$house['is_rentable']) {
        $status = 'Niet verhuurbaar';
        $statusClass = 'status--not-rentable';
        $availabilityRank = 2;
    } elseif ($occupied) {
        $status = 'Niet beschikbaar';
        $statusClass = 'status--occupied';
        $availabilityRank = 1;
    } else {
        $status = 'Beschikbaar';
        $statusClass = 'status--available';
        $availabilityRank = 0;
    }

    $availabilityRows[] = [
        'house' => $house,
        'next_period' => $nextPeriod,
        'status' => $status,
        'status_class' => $statusClass,
        'availability_rank' => $availabilityRank,
    ];
}

if ($availabilitySort === 'availability') {
    usort($availabilityRows, static function ($a, $b): int {
        $availabilityComparison = $a['availability_rank'] <=> $b['availability_rank'];
        if ($availabilityComparison !== 0) {
            return $availabilityComparison;
        }

        $typeComparison = strnatcasecmp((string) $a['house']['type'], (string) $b['house']['type']);
        if ($typeComparison !== 0) {
            return $typeComparison;
        }

        return strnatcasecmp(
            (string) $a['house']['house_number'],
            (string) $b['house']['house_number']
        );
    });
}

// fetch all movements (arrivals and departures) in the next 90 days, 
// along with the house and guest information
$movements = $pdo->query(
    "SELECT r.id, r.start_date AS date, 'Aankomst' AS movement,
            h.type, h.house_number, u.name AS guest_name
     FROM reservations r
     JOIN Houses h ON h.id = r.house_id
     JOIN users u ON u.id = r.tenant_id
     WHERE r.start_date >= NOW() AND r.start_date < DATE_ADD(NOW(), INTERVAL 90 DAY)
     UNION ALL
     SELECT r.id, r.end_date AS date, 'Vertrek' AS movement,
            h.type, h.house_number, u.name AS guest_name
     FROM reservations r
     JOIN Houses h ON h.id = r.house_id
     JOIN users u ON u.id = r.tenant_id
     WHERE r.end_date >= NOW() AND r.end_date < DATE_ADD(NOW(), INTERVAL 90 DAY)
     ORDER BY date"
)->fetchAll();

$edit = null;
$editId = filter_input(INPUT_GET, 'bewerk', FILTER_VALIDATE_INT);
if ($editId) {
    $editStmt = $pdo->prepare(
        'SELECT * FROM reservations WHERE id = ?'
    );
    $editStmt->execute([$editId]);
    $edit = $editStmt->fetch();
}

// data for the owner form: all accounts except admins, all houses with their current owner
$ownerAccounts = $pdo->query(
    "SELECT id, name, email, role FROM users WHERE role <> 'admin' ORDER BY name"
)->fetchAll();

$ownerHouses = $pdo->query(
    'SELECT h.id, h.type, h.house_number, h.owner_id, u.name AS owner_name
     FROM Houses h
     LEFT JOIN users u ON u.id = h.owner_id
     ORDER BY h.type, h.house_number'
)->fetchAll();

// overview of the current owners and their houses
$ownerOverview = [];
foreach ($ownerHouses as $ownerHouse) {
    if ($ownerHouse['owner_id']) {
        $ownerOverview[$ownerHouse['owner_name']][] = $ownerHouse['type'] . '-' . $ownerHouse['house_number'];
    }
}

function money($amount): string
{
    return '&euro; ' . number_format((float) $amount, 2, ',', '.');
}

// Fetch the selected month and tenant ID from the GET parameters
$month = $_GET['month'] ?? '';
$tenantId = filter_input(INPUT_GET, 'tenant_id', FILTER_VALIDATE_INT);

$where = [];
$params = [];

if ($month !== '') {
    // Validate the month format (YYYY-MM)
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
        $errors[] = 'Kies een geldige maand.';
    } else {
        $monthStart = $month . '-01 00:00:00';
        $nextMonth = (new DateTimeImmutable($monthStart))
            ->modify('+1 month')
            ->format('Y-m-d H:i:s');

        // Reservations that overlap the selected month
        $where[] = 'r.start_date < ? AND r.end_date > ?';
        $params[] = $nextMonth;
        $params[] = $monthStart;
    }
}

if ($tenantId === false) {
    $errors[] = 'Kies een geldige gast.';
} elseif ($tenantId !== null) {
    $where[] = 'r.tenant_id = ?';
    $params[] = $tenantId;
}

$sql = 'SELECT r.*, u.name AS guest_name, u.email AS guest_email,
               h.type, h.house_number
        FROM reservations r
        JOIN users u ON u.id = r.tenant_id
        JOIN Houses h ON h.id = r.house_id';

if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}

$sql .= ' ORDER BY r.start_date DESC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$reservations = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="nl">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Parkbeheer</title>
    <link rel="stylesheet" href="/Eindexamen2026/public/beheerder/beheerder.css">
    <link rel="stylesheet" href="/Eindexamen2026/public/css/stylesheet.css">
</head>

<body>
    <?php require_once $_SERVER['DOCUMENT_ROOT'] . '/Eindexamen2026/public/partials/header.php'; ?>
    <main class="beheerder">
        <h1>Parkbeheer</h1>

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

        <nav class="tabs" aria-label="Parkbeheer secties">
            <a href="#reserveringen">Reserveringen</a>
            <a href="#inkomsten">Omzet</a>
            <a href="#beschikbaarheid">Beschikbaarheid</a>
            <a href="#bewegingen">Aankomst en vertrek</a>
            <a href="#eigenaren">Eigenaren</a>
        </nav>

        <section id="reserveringen" class="beheerder-card">
            <h2><?= $edit ? 'Reservering wijzigen' : 'Nieuwe reservering' ?></h2>
            <form class="reservation-form" method="post">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="<?= $edit ? 'update' : 'create' ?>">
                <?php if ($edit): ?>
                    <input type="hidden" name="reservation_id" value="<?= h($edit['id']) ?>">
                <?php endif; ?>


                <label for="tenant-search">Zoek gast
                    <input
                        name="tenant_search"
                        type="search"
                        id="tenant-search"
                        placeholder="Zoek op naam of e-mailadres, en klik dan op de lijst"></label>

                <label>Gast
                    <select name="tenant_id" id="tenant-select" required>
                        <option value="">Kies een gast</option>
                        <?php foreach ($customers as $customer): ?>
                            <option value="<?= h($customer['id']) ?>" <?= $edit && (int) $edit['tenant_id'] === (int) $customer['id'] ? 'selected' : '' ?>>
                                <?= h($customer['name']) ?> (<?= h($customer['email']) ?>)
                            </option>
                        <?php endforeach; ?>

                    </select>
                </label>

                <label>Huis
                    <select name="house_id" required>
                        <option value="">Kies een huis</option>
                        <?php foreach ($houses as $house): ?>
                            <?php if ($house['is_rentable']): ?>
                                <option value="<?= h($house['id']) ?>" <?= $edit && (int) $edit['house_id'] === (int) $house['id'] ? 'selected' : '' ?>>
                                    <?= h($house['type']) ?>-<?= h($house['house_number']) ?>
                                </option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Aankomst
                    <input type="datetime-local" name="start_date" required
                        value="<?= h($edit ? date('Y-m-d\TH:i', strtotime($edit['start_date'])) : '') ?>">
                </label>
                <label>Vertrek
                    <input type="datetime-local" name="end_date" required
                        value="<?= h($edit ? date('Y-m-d\TH:i', strtotime($edit['end_date'])) : '') ?>">
                </label>
                <label>Prijs (&euro;)
                    <input type="number" name="price" min="0" step="0.01" required
                        value="<?= h($edit ? $edit['price'] : '') ?>">
                </label>
                <label>Reserveringsnummer
                    <input type="text" name="reservation_number" maxlength="20" required
                        value="<?= h($edit ? $edit['reservation_number'] : '') ?>">
                </label>
                <label class="checkbox">
                    <input type="checkbox" name="preference_booking" <?= $edit && $edit['preference_booking'] ? 'checked' : '' ?>>
                    Voorkeursboekingen
                </label>
                <button type="submit"><?= $edit ? 'Wijzig reservering' : 'Maak reservering' ?></button>
                <?php if ($edit): ?>
                    <a class="button secondary" href="index.php">Annuleren</a>
                <?php endif; ?>
            </form>

            <h3>Alle reserveringen</h3>
            <div class="table-wrap">
                <form method="get" action="#reserveringen">
                    <label>
                        Maand
                        <input type="month" name="month" placeholder="YYYY-MM" value="<?= h($month) ?>">
                    </label>

                    <label for="reservation-search">Zoek gast
                        <input
                            name="reservation_search"
                            type="search"
                            id="reservation-search"
                            placeholder="Zoek op naam"></label>
                    </label>
                    <label>
                        Gast
                        <select name="tenant_id" id="reservation-select">
                            <option value="">Alle gasten</option>
                            <?php foreach ($customers as $customer): ?>
                                <option
                                    value="<?= h($customer['id']) ?>"
                                    <?= $tenantId === (int) $customer['id'] ? 'selected' : '' ?>>
                                    <?= h($customer['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <button type="submit">Filter</button>
                    <a href="index.php#reserveringen">Wis filters</a>
                </form>
                <table>
                    <thead>
                        <tr>
                            <th>Nr.</th>
                            <th>Gast</th>
                            <th>Huis</th>
                            <th>Aankomst</th>
                            <th>Vertrek</th>
                            <th>Prijs</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($reservations as $reservation): ?>
                            <tr>
                                <td><?= h($reservation['reservation_number']) ?></td>
                                <td><?= h($reservation['guest_name']) ?></td>
                                <td><?= h($reservation['type'] . '-' . $reservation['house_number']) ?></td>
                                <td><?= h(date('d-m-Y H:i', strtotime($reservation['start_date']))) ?></td>
                                <td><?= h(date('d-m-Y H:i', strtotime($reservation['end_date']))) ?></td>
                                <td><?= money($reservation['price']) ?></td>
                                <td><a href="?bewerk=<?= h($reservation['id']) ?>#reserveringen">Wijzig</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section id="inkomsten" class="beheerder-card">
            <h2>Omzet</h2>
            <p class="total">Totale omzet in <?php echo date('Y'); ?>: <strong><?= money($totalRevenue) ?></strong></p>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Huis</th>
                            <th>Omzet per huis in <?php echo date('Y'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($revenuePerHouse as $row): ?>
                            <tr>
                                <td><?= h($row['type'] . '-' . $row['house_number']) ?></td>
                                <td><?= money($row['revenue']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section id="beschikbaarheid" class="beheerder-card">
            <h2>Beschikbaarheid</h2>
            <h3>Huidige status per huis</h3>
            <form method="get" action="#beschikbaarheid">
                <?php if ($month !== ''): ?>
                    <input type="hidden" name="month" value="<?= h($month) ?>">
                <?php endif; ?>
                <?php if ($tenantId): ?>
                    <input type="hidden" name="tenant_id" value="<?= h((string) $tenantId) ?>">
                <?php endif; ?>
                <?php if ($editId): ?>
                    <input type="hidden" name="bewerk" value="<?= h((string) $editId) ?>">
                <?php endif; ?>
                <label for="availability-sort">Sorteren op</label>
                <select id="availability-sort" name="availability_sort">
                    <option value="house" <?= $availabilitySort === 'house' ? 'selected' : '' ?>>Huisnummer</option>
                    <option value="availability" <?= $availabilitySort === 'availability' ? 'selected' : '' ?>>Beschikbaarheid</option>
                </select>
                <button type="submit">Sorteren</button>
            </form>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Huis</th>
                            <th>Nu</th>
                            <th>Eerstvolgende bezette periode</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($availabilityRows as $row): ?>
                            <tr>
                                <td><?= h($row['house']['type'] . '-' . $row['house']['house_number']) ?></td>
                                <td><span class="status <?= $row['status_class'] ?>"><?= h($row['status']) ?></span></td>
                                <td>
                                    <?= $row['next_period']
                                        ? h(date('d-m-Y H:i', strtotime($row['next_period']['start_date'])) . ' t/m ' . date('d-m-Y H:i', strtotime($row['next_period']['end_date'])))
                                        : '-' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

        </section>

        <section id="bezetting" class="beheerder-card">
            <h3>Alle komende en lopende bezette periodes:</h3>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Huis</th>
                            <th>Bezet van</th>
                            <th>Bezet tot</th>
                            <th>Gast</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($availability as $period): ?>
                            <tr>
                                <td><?= h($period['type'] . '-' . $period['house_number']) ?></td>
                                <td><?= h(date('d-m-Y H:i', strtotime($period['start_date']))) ?></td>
                                <td><?= h(date('d-m-Y H:i', strtotime($period['end_date']))) ?></td>
                                <td><?= h($period['guest_name']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section id="bewegingen" class="beheerder-card">
            <h2>Aankomsten en vertrekken (komende 90 dagen)</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Datum en tijd</th>
                            <th>Beweging</th>
                            <th>Huis</th>
                            <th>Gast</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($movements as $movement): ?>
                            <tr>
                                <td><?= h(date('d-m-Y H:i', strtotime($movement['date']))) ?></td>
                                <td><?= h($movement['movement']) ?></td>
                                <td><?= h($movement['type'] . '-' . $movement['house_number']) ?></td>
                                <td><?= h($movement['guest_name']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- make an account an owner and link houses to it -->
        <section id="eigenaren" class="beheerder-card">
            <h2>Eigenaren</h2>

            <?php if (!empty($ownerFlash['success'])): ?>
                <div class="notice"><?= h($ownerFlash['success']) ?></div>
            <?php endif; ?>
            <?php if (!empty($ownerFlash['errors'])): ?>
                <div class="errors">
                    <?php foreach ($ownerFlash['errors'] as $ownerError): ?>
                        <p><?= h($ownerError) ?></p>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <p class="hint">
                Kies een account en de huisjes die bij dit account horen. Het account wordt eigenaar.
                Een huisje dat al een andere eigenaar heeft, gaat over naar dit account.
            </p>

            <form class="reservation-form" method="post" action="index.php#eigenaren">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="make_owner">

                <label>Account
                    <select name="owner_user_id" required>
                        <option value="">Kies een account</option>
                        <?php foreach ($ownerAccounts as $ownerAccount): ?>
                            <option value="<?= h((string) $ownerAccount['id']) ?>">
                                <?= h($ownerAccount['name']) ?> (<?= h($ownerAccount['email']) ?>)<?= $ownerAccount['role'] === 'owner' ? ' - al eigenaar' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <fieldset class="owner-houses">
                    <legend>Huisjes koppelen</legend>
                    <?php foreach ($ownerHouses as $ownerHouse): ?>
                        <label class="checkbox">
                            <input type="checkbox" name="owner_house_ids[]" value="<?= h((string) $ownerHouse['id']) ?>">
                            <?= h($ownerHouse['type'] . '-' . $ownerHouse['house_number']) ?>
                            <?php if ($ownerHouse['owner_name']): ?>
                                <small>(<?= h($ownerHouse['owner_name']) ?>)</small>
                            <?php endif; ?>
                        </label>
                    <?php endforeach; ?>
                </fieldset>

                <button type="submit">Maak eigenaar en koppel huisjes</button>
            </form>

            <h3>Huidige eigenaren</h3>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Eigenaar</th>
                            <th>Huisjes</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$ownerOverview): ?>
                            <tr>
                                <td colspan="2">Er zijn nog geen huisjes aan een eigenaar gekoppeld.</td>
                            </tr>
                        <?php endif; ?>
                        <?php foreach ($ownerOverview as $ownerName => $ownerHouseNames): ?>
                            <tr>
                                <td><?= h($ownerName) ?></td>
                                <td><?= h(implode(', ', $ownerHouseNames)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
    <?php require_once $_SERVER['DOCUMENT_ROOT'] . '/Eindexamen2026/public/partials/footer.html'; ?>
</body>
<script>
    document.addEventListener('DOMContentLoaded', () => {
        const reservationCreateSearch = document.getElementById('tenant-search');
        const reservationCreateSelect = document.getElementById('tenant-select');

        reservationCreateSearch.addEventListener('input', () => {
            const query = reservationCreateSearch.value.trim().toLowerCase();
            const selected = reservationCreateSelect.selectedOptions[0];

            if (selected && selected.value && !selected.textContent.toLowerCase().includes(query)) {
                reservationCreateSelect.value = '';
            }

            for (const option of reservationCreateSelect.options) {
                option.hidden = option.value !== '' &&
                    !option.textContent.toLowerCase().includes(query);
            }
        });

        const reservationListSearch = document.getElementById('reservation-search');
        const reservationListSelect = document.getElementById('reservation-select');

        reservationListSearch.addEventListener('input', () => {
            const query = reservationListSearch.value.trim().toLowerCase();
            const selected = reservationListSelect.selectedOptions[0];

            if (selected && selected.value && !selected.textContent.toLowerCase().includes(query)) {
                reservationListSelect.value = '';
            }

            for (const option of reservationListSelect.options) {
                option.hidden = option.value !== '' &&
                    !option.textContent.toLowerCase().includes(query);
            }
        });
    });
</script>

</html>