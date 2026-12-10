<?php
// TEMPORARY: show PHP errors on screen instead of "HTTP ERROR 500" (remove when done)
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/database.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/auth.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/booking.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/mail/mail.php";

orderRequireCustomer();
// ---------------------------------------------------------------------------
// Read the choice from the search page
// ---------------------------------------------------------------------------

$arrival   = $_GET['arrival'] ?? '';
$departure = $_GET['departure'] ?? '';
$guests    = $_GET['guests'] ?? '';
$hasPet    = isset($_GET['has_pet']);

// a specific house (preference, costs extra) or the first available house of the group (no preference)
$preferredHouseId = filter_var($_GET['house_id'] ?? '', FILTER_VALIDATE_INT) ?: null;
$defaultHouseId   = filter_var($_GET['default_house_id'] ?? '', FILTER_VALIDATE_INT) ?: null;
$hasPreference    = $preferredHouseId !== null;

$errors      = [];
$formErrors  = [];
$house       = null;
$price       = null;
$periods     = [];
$reservation = null;

function isValidIban(string $iban): bool
{
    $iban = strtoupper(preg_replace('/\s+/', '', $iban));

    if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $iban)) {
        return false;
    }

    $length = strlen($iban);
    if ($length < 15 || $length > 34) {
        return false;
    }

    $rearranged = substr($iban, 4) . substr($iban, 0, 4);
    $numericIban = '';

    foreach (str_split($rearranged) as $character) {
        $numericIban .= ctype_alpha($character)
            ? (string) (ord($character) - ord('A') + 10)
            : $character;
    }

    $remainder = 0;
    foreach (str_split($numericIban) as $digit) {
        $remainder = ($remainder * 10 + (int) $digit) % 97;
    }

    return $remainder === 1;
}

// link back to the search page with the same search criteria
$searchUrl = 'home.php?' . http_build_query([
    'arrival'    => $arrival,
    'departure'  => $departure,
    'house_type' => 'all',
    'guests'     => $guests,
] + ($hasPet ? ['has_pet' => 'on'] : []));

// ---------------------------------------------------------------------------
// Confirmation after booking
// ---------------------------------------------------------------------------

if (isset($_GET['reservation'])) {
    $statement = $pdo->prepare(
        'SELECT r.*, h.type, h.house_number, u.name AS customer_name
         FROM reservations r
         JOIN Houses h ON h.id = r.house_id
         JOIN users u ON u.id = r.tenant_id
         WHERE r.reservation_number = ?'
    );
    $statement->execute([$_GET['reservation']]);
    $reservation = $statement->fetch();

    // only the person who made the booking may see it
    if (!$reservation || !in_array($reservation['reservation_number'], $_SESSION['own_reservations'] ?? [], true)) {
        $reservation = null;
        $errors[] = 'Deze reservering is niet gevonden.';
    }
}

// ---------------------------------------------------------------------------
// Check the stay and the chosen house
// ---------------------------------------------------------------------------

if (!isset($_GET['reservation'])) {
    $check   = checkSearchCriteria($arrival, $departure, 'all', (string) $guests);
    $errors  = $check['errors'];
    $periods = $check['periods'];

    if (empty($errors)) {
        $houseId = $preferredHouseId ?? $defaultHouseId;

        if ($houseId === null) {
            $errors[] = 'Er is geen huisje gekozen.';
        } else {
            $result = findAvailableHouses($pdo, $arrival, $departure, (int) $guests, 'all', $hasPet, $houseId);
            $house  = $result[0] ?? null;

            // no preference and the house is booked in the meantime: take another house that is the same
            if ($house === null && !$hasPreference) {
                $statement = $pdo->prepare('SELECT * FROM Houses WHERE id = ?');
                $statement->execute([$houseId]);
                $chosen = $statement->fetch();

                if ($chosen) {
                    $others = findAvailableHouses($pdo, $arrival, $departure, (int) $guests, $chosen['type'], $hasPet);
                    foreach ($others as $other) {
                        if (
                            $other['pets_allowed'] == $chosen['pets_allowed']
                            && $other['double_beds'] == $chosen['double_beds'] && $other['single_beds'] == $chosen['single_beds']
                        ) {
                            $house = $other;
                            break;
                        }
                    }
                }
            }

            if ($house === null) {
                $errors[] = 'Dit huisje is in deze periode niet (meer) beschikbaar. Kies een ander huisje.';
            }
        }
    }

    if ($house !== null) {
        $periods = addHolidayInfo($pdo, $periods);
        $price   = calculatePrice($house['type'], $periods, $hasPet, $hasPreference);
    }
}

// ---------------------------------------------------------------------------
// Booking form
// ---------------------------------------------------------------------------

$customer = ['name' => '', 'address' => '', 'city' => '', 'email' => '', 'phone' => '', 'postal_code' => '', 'bank_account' => ''];
$createAccount = false;
$hasRecentBooking = isset($_SESSION['last_booking_at'])
    && (int) $_SESSION['last_booking_at'] >= time() - 3600;

// fill in the details of a logged in customer
if (isLoggedIn()) {
    $statement = $pdo->prepare('SELECT name, email, phone, area, postal_code, bank_account_nr FROM users WHERE id = ?');
    $statement->execute([currentUser()['id']]);
    if ($user = $statement->fetch()) {
        $customer['name']  = $user['name'];
        $customer['email'] = $user['email'];
        $customer['phone'] = $user['phone'];
        $customer['postal_code'] = $user['postal_code'];
        $customer['bank_account'] = $user['bank_account_nr'] ?? '';

        // the address and city are saved together in 'area': "street 1, city"
        $position = strrpos($user['area'], ', ');
        if ($position !== false) {
            $customer['address'] = substr($user['area'], 0, $position);
            $customer['city']    = substr($user['area'], $position + 2);
        } else {
            $customer['city'] = $user['area'];
        }
    }
}

if ($house !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $customer = [
        'name'    => trim($_POST['name'] ?? ''),
        'address' => trim($_POST['address'] ?? ''),
        'city'    => trim($_POST['city'] ?? ''),
        'email'   => trim($_POST['email'] ?? ''),
        'phone'   => trim($_POST['phone'] ?? ''),
        'postal_code' => trim($_POST['postal_code'] ?? ''),
        'bank_account' => trim($_POST['bank_account'] ?? ''),
    ];
    $createAccount = !isLoggedIn() && isset($_POST['create_account']);
    $password      = $_POST['password'] ?? '';
    $confirm       = $_POST['password_confirm'] ?? '';

    if (strlen($customer['name']) < 2 || strlen($customer['name']) > 50) {
        $formErrors[] = 'Vul je naam in (2 tot 50 tekens).';
    }
    if ($customer['address'] === '') {
        $formErrors[] = 'Vul je adres in.';
    }
    if ($customer['city'] === '') {
        $formErrors[] = 'Vul je woonplaats in.';
    }
    if ($customer['postal_code'] === '') {
        $formErrors[] = 'Vul je postcode in.';
    }
    if ($customer['bank_account'] !== '') {
        $customer['bank_account'] = strtoupper(preg_replace('/\s+/', '', $customer['bank_account']));
        if (!isValidIban($customer['bank_account'])) {
            $formErrors[] = 'Vul een geldig IBAN bankrekeningnummer in.';
        }
    }
    if (empty($customer['bank_account'])) {
        $formErrors[] = 'Vul je bankrekeningnummer in.';
    }

    // adress and city are saved together in users.area (max 50 characters)
    $area = $customer['address'] . ', ' . $customer['city'];
    if (strlen($area) > 50) {
        $formErrors[] = 'Je adres en woonplaats zijn samen te lang (maximaal 48 tekens).';
    }
    if (!filter_var($customer['email'], FILTER_VALIDATE_EMAIL) || strlen($customer['email']) > 100) {
        $formErrors[] = 'Vul een geldig e-mailadres in.';
    }
    if (!preg_match('/^[0-9+\-\s()]{8,15}$/', $customer['phone'])) {
        $formErrors[] = 'Vul een geldig telefoonnummer in (8 tot 15 tekens).';
    }

    if ($createAccount) {
        if (strlen($password) < 6) {
            $formErrors[] = 'Je wachtwoord is te kort, minimaal 6 tekens.';
        }
        if ($password !== $confirm) {
            $formErrors[] = 'De wachtwoorden zijn niet hetzelfde.';
        }
    }

    // is there already a customer with this email address?
    // customers that booked without an account have an empty password (they can't log in)
    // to be replaced with a auto generated password for extra security.
    $existingUser = null;
    if (!isLoggedIn()) {
        $statement = $pdo->prepare('SELECT id, password FROM users WHERE email = ?');
        $statement->execute([$customer['email']]);
        $existingUser = $statement->fetch() ?: null;

        if ($existingUser !== null && $existingUser['password'] !== '') {
            $formErrors[] = 'Er bestaat al een account met dit e-mailadres. Log eerst in om te boeken.';
        }
    }

    // check to see if this order has already been placed, like when the user goes back to the previous page
    // after the booking is completed, and then clicks the "book" button again
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM reservations r
             JOIN users u ON u.id = r.tenant_id
             WHERE u.email = ? AND r.house_id = ? AND r.start_date = ? AND r.end_date = ?'
    );
    $statement->execute([$customer['email'], $house['id'], $arrival . ' 14:00:00', $departure . ' 10:00:00']);
    if ((int) $statement->fetchColumn() > 0) {
        $formErrors[] = 'Je hebt deze reservering al geplaatst.';
    }

    if (empty($formErrors)) {
        try {
            $pdo->beginTransaction();

            // lock the house so two customers can't book it at the same time
            $statement = $pdo->prepare('SELECT id FROM Houses WHERE id = ? FOR UPDATE');
            $statement->execute([$house['id']]);

            // check again if the house is still available
            if (empty(findAvailableHouses($pdo, $arrival, $departure, (int) $guests, 'all', $hasPet, (int) $house['id']))) {
                throw new RuntimeException('Dit huisje is net door iemand anders geboekt. Kies een ander huisje.');
            }

            // save the customer details in the users table, every reservation belongs to a user (tenant_id)
            // without an account the password stays empty, so nobody can log in with it
            $passwordHash = $createAccount ? password_hash($password, PASSWORD_DEFAULT) : hexdec(random_bytes(16)); // random password for customers without an account

            if (isLoggedIn()) {
                // logged in: update the details of the own account
                $tenantId  = (int) currentUser()['id'];
                $statement = $pdo->prepare('UPDATE users SET name = ?, phone = ?, area = ?, postal_code = ?, bank_account_nr = ? WHERE id = ?');
                $statement->execute([$customer['name'], $customer['phone'], $area, $customer['postal_code'], $customer['bank_account'], $tenantId]);
            } elseif ($existingUser !== null) {
                // booked before without an account: update the details (and set a password for a new account)
                $tenantId  = (int) $existingUser['id'];
                $statement = $pdo->prepare('UPDATE users SET name = ?, password = ?, phone = ?, area = ?, postal_code = ?, bank_account_nr = ? WHERE id = ?');
                $statement->execute([$customer['name'], $passwordHash, $customer['phone'], $area, $customer['postal_code'], $customer['bank_account'], $tenantId]);
            } else {
                // new customer
                $statement = $pdo->prepare(
                    'INSERT INTO users (name, email, password, phone, postal_code, area, bank_account_nr)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $statement->execute([
                    $customer['name'],
                    $customer['email'],
                    $passwordHash,
                    $customer['phone'],
                    $customer['postal_code'],
                    $area,
                    $customer['bank_account'],
                ]);
                $tenantId = (int) $pdo->lastInsertId();
            }

            $reservationNumber = createReservationNumber($pdo);

            // price = total price (rent + cleaning + preference costs)
            $statement = $pdo->prepare(
                "INSERT INTO reservations
                    (tenant_id, house_id, start_date, end_date, price, reservation_number, preference_booking, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'confirmed')"
            );
            $statement->execute([
                $tenantId,
                $house['id'],
                $arrival . ' 14:00:00',
                $departure . ' 10:00:00',
                $price['total'],
                $reservationNumber,
                $hasPreference ? 1 : 0,
            ]);

            $pdo->commit();

            // log the customer in with the new account
            if ($createAccount) {
                session_regenerate_id(true);
                $_SESSION['user_id']    = $tenantId;
                $_SESSION['user_name']  = $customer['name'];
                $_SESSION['user_email'] = $customer['email'];
                $_SESSION['user_role']  = 'customer';
            }

            // remember which reservations this visitor made
            $_SESSION['own_reservations'][] = $reservationNumber;
            $_SESSION['last_booking_at'] = time();

            // send a confirmation email to the customer (the booking is already saved, also when this fails)
            $mailSent = sendBookingConfirmation([
                'email'              => $customer['email'],
                'name'               => $customer['name'],
                'house'              => houseTypeName($house['type']) . ' ' . $house['house_number'],
                'period'             => formatDate(DateTime::createFromFormat('!Y-m-d', $arrival)) . ' t/m '
                    . formatDate(DateTime::createFromFormat('!Y-m-d', $departure)) . ' (' . describePeriods($periods) . ')',
                'total'              => formatMoney($price['total']),
                'reservation_number' => $reservationNumber,
            ]);

            // remember the result to show it on the confirmation page
            $_SESSION['confirmation_mail'][$reservationNumber] = $mailSent ? $customer['email'] : false;

            header('Location: booking.php?reservation=' . urlencode($reservationNumber));
            exit;
        } catch (RuntimeException $exception) {
            $pdo->rollBack();
            $formErrors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $formErrors[] = 'Er ging iets mis bij het opslaan van je reservering: ' . $exception->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Boeken</title>

    <link rel="stylesheet" type="text/css" href="/Eindexamen2026/public/css/stylesheet.css">
</head>

<body class="body">
    <?php require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/public/partials/header.php"; ?>
    <main class="search--main">

        <?php if ($reservation !== null): ?>
            <!-- confirmation after booking -->
            <section class="search--panel booking--confirmation">
                <h1>Je reservering is opgeslagen</h1>

                <?php $mailTo = $_SESSION['confirmation_mail'][$reservation['reservation_number']] ?? null; ?>
                <?php if ($mailTo): ?>
                    <p class="booking--notice">We hebben een bevestiging gestuurd naar <strong><?php echo htmlspecialchars($mailTo); ?></strong>.</p>
                <?php elseif ($mailTo === false): ?>
                    <p class="search--errors">De bevestigingsmail kon niet worden verstuurd. Bewaar je reserveringsnummer goed.</p>
                <?php endif; ?>
                <p>Reserveringsnummer: <strong><?php echo htmlspecialchars($reservation['reservation_number']); ?></strong></p>

                <dl class="booking--details">
                    <dt>Huisje</dt>
                    <dd><?php echo htmlspecialchars(houseTypeName($reservation['type'])); ?> <?php echo htmlspecialchars($reservation['house_number']); ?></dd>
                    <dt>Periode</dt>
                    <dd>
                        <?php echo formatDate(new DateTime($reservation['start_date'])); ?> t/m
                        <?php echo formatDate(new DateTime($reservation['end_date'])); ?>
                        (<?php echo htmlspecialchars(describePeriods(getStayPeriods(
                                new DateTime(substr($reservation['start_date'], 0, 10)),
                                new DateTime(substr($reservation['end_date'], 0, 10))
                            ) ?? [])); ?>)
                    </dd>
                    <dt>Naam</dt>
                    <dd><?php echo htmlspecialchars($reservation['customer_name']); ?></dd>
                    <dt>Totaalprijs</dt>
                    <dd><strong><?php echo formatMoney((float) $reservation['price']); ?></strong></dd>
                </dl>

                <a href="home.php"><button class="house--book" type="button">Terug naar zoeken</button></a>
            </section>

        <?php elseif ($house === null): ?>
            <!-- something is wrong with the chosen stay or house -->
            <section class="search--panel">
                <h1>Boeken</h1>
                <div class="search--errors">
                    <?php foreach ($errors as $error): ?>
                        <p><?php echo htmlspecialchars($error); ?></p>
                    <?php endforeach; ?>
                </div>
                <p class="booking--back"><a href="<?php echo htmlspecialchars($searchUrl); ?>">&larr; Terug naar zoeken</a></p>
            </section>

        <?php else: ?>
            <p class="booking--back"><a href="<?php echo htmlspecialchars($searchUrl); ?>">&larr; Zoekopdracht aanpassen</a></p>

            <div class="booking--columns">
                <!-- information about the house -->
                <section class="search--panel">
                    <img class="booking--photo" src="<?php echo htmlspecialchars(housePhoto($house['type'])); ?>"
                        alt="Foto van een <?php echo htmlspecialchars(strtolower(houseTypeName($house['type']))); ?>">
                    <span class="house--type house--type-<?php echo htmlspecialchars($house['type']); ?>"><?php echo htmlspecialchars($house['type']); ?>-huis</span>
                    <h1 class="booking--title">
                        <?php if ($hasPreference): ?>
                            <?php echo htmlspecialchars(houseTypeName($house['type'])); ?> <?php echo htmlspecialchars($house['house_number']); ?>
                        <?php else: ?>
                            <?php echo htmlspecialchars(houseTypeName($house['type'])); ?> voor <?php echo htmlspecialchars($house['capacity']); ?> personen
                        <?php endif; ?>
                    </h1>

                    <!-- short description from the database -->
                    <p class="booking--description"><?php echo nl2br(htmlspecialchars($house['description'])); ?></p>

                    <!-- extra information -->
                    <h2>Extra informatie</h2>
                    <dl class="booking--details">
                        <dt>Soort huis</dt>
                        <dd><?php echo htmlspecialchars(houseTypeName($house['type'])); ?></dd>

                        <dt>Huisje</dt>
                        <dd>
                            <?php if ($hasPreference): ?>
                                Huisje <?php echo htmlspecialchars($house['house_number']); ?> (jouw voorkeur)
                            <?php else: ?>
                                Geen voorkeur, wij kiezen een vrij huisje voor je
                            <?php endif; ?>
                        </dd>

                        <dt>Geschikt voor</dt>
                        <dd>max. <?php echo htmlspecialchars($house['capacity']); ?> personen (jullie komen met <?php echo htmlspecialchars($guests); ?>)</dd>

                        <dt>Huisdieren</dt>
                        <dd><?php echo $house['pets_allowed'] ? 'Ja, toegestaan' : 'Nee, niet toegestaan'; ?></dd>

                        <dt>Voorzieningen</dt>
                        <dd>
                            <?php echo htmlspecialchars($house['appliances']); ?><br>
                            <?php echo $house['has_internet'] ? 'Internet' : 'Geen internet'; ?><br>
                            <?php echo htmlspecialchars($house['double_beds']); ?> tweepersoonsbed(den),
                            <?php echo htmlspecialchars($house['single_beds']); ?> eenpersoonsbed(den)
                        </dd>

                        <dt>Periode</dt>
                        <dd>
                            <?php echo formatDate(DateTime::createFromFormat('!Y-m-d', $arrival)); ?> t/m
                            <?php echo formatDate(DateTime::createFromFormat('!Y-m-d', $departure)); ?>
                            <ul class="booking--periods">
                                <?php foreach ($periods as $period): ?>
                                    <li>
                                        <?php echo ucfirst($period['type']); ?>:
                                        <?php echo $period['start']->format('d-m-Y'); ?> t/m <?php echo $period['end']->format('d-m-Y'); ?>
                                        <?php echo $period['holiday'] ? '(schoolvakantie)' : '(40% korting)'; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </dd>
                    </dl>

                    <!-- cost overview -->
                    <h2>Kosten</h2>
                    <table class="house--price booking--price">
                        <tr>
                            <td>Huurprijs (<?php echo htmlspecialchars(describePeriods($periods)); ?>)</td>
                            <td><?php echo formatMoney($price['base_rent']); ?></td>
                        </tr>
                        <?php if ($price['discount'] > 0): ?>
                            <tr class="house--discount">
                                <td>Korting buiten schoolvakantie</td>
                                <td>- <?php echo formatMoney($price['discount']); ?></td>
                            </tr>
                        <?php endif; ?>
                        <tr class="booking--subtotal">
                            <td>Totaal huurkosten</td>
                            <td><?php echo formatMoney($price['rent']); ?></td>
                        </tr>
                        <tr>
                            <td>Schoonmaakkosten <?php echo htmlspecialchars(strtolower(houseTypeName($house['type']))); ?></td>
                            <td><?php echo formatMoney(CLEANING_PRICES[$house['type']]); ?></td>
                        </tr>
                        <?php if ($hasPet): ?>
                            <tr>
                                <td>Extra schoonmaakkosten huisdier</td>
                                <td><?php echo formatMoney(PET_CLEANING_PRICE); ?></td>
                            </tr>
                        <?php endif; ?>
                        <tr class="booking--subtotal">
                            <td>Totaal schoonmaakkosten</td>
                            <td><?php echo formatMoney($price['cleaning']); ?></td>
                        </tr>
                        <?php if ($hasPreference): ?>
                            <tr>
                                <td>Voorkeurskosten (huisje <?php echo htmlspecialchars($house['house_number']); ?>)</td>
                                <td><?php echo formatMoney($price['preference']); ?></td>
                            </tr>
                        <?php endif; ?>
                        <tr class="house--total">
                            <td>Totaalprijs</td>
                            <td><?php echo formatMoney($price['total']); ?></td>
                        </tr>
                    </table>
                </section>

                <!-- booking form -->
                <section class="search--panel">
                    <h2>Jouw gegevens</h2>

                    <?php if (!empty($formErrors)): ?>
                        <div class="search--errors">
                            <?php foreach ($formErrors as $error): ?>
                                <p><?php echo htmlspecialchars($error); ?></p>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <form class="booking--form" method="POST" data-recent-booking="<?php echo $hasRecentBooking ? 'true' : 'false'; ?>">
                        <div class="search--field">
                            <label for="name">Naam</label>
                            <input type="text" id="name" name="name" maxlength="50" value="<?php echo htmlspecialchars($customer['name']); ?>" required>
                        </div>
                        <div class="search--field">
                            <label for="address">Adres</label>
                            <input type="text" id="address" name="address" maxlength="46" placeholder="Straat en huisnummer" value="<?php echo htmlspecialchars($customer['address']); ?>" required>
                        </div>
                        <div class="search--field">
                            <label for="city">Woonplaats</label>
                            <input type="text" id="city" name="city" maxlength="46" value="<?php echo htmlspecialchars($customer['city']); ?>" required>
                        </div>
                        <div class="search--field">
                            <label for="email">E-mailadres</label>
                            <input type="email" id="email" name="email" maxlength="100" value="<?php echo htmlspecialchars($customer['email']); ?>" required>
                        </div>
                        <div class="search--field">
                            <label for="phone">Telefoonnummer</label>
                            <input type="tel" id="phone" name="phone" maxlength="15" value="<?php echo htmlspecialchars($customer['phone']); ?>" required>
                        </div>
                        <div class="search--field">
                            <label for="postal_code">Postcode</label>
                            <input type="text" id="postal_code" name="postal_code" maxlength="10" value="<?php echo htmlspecialchars($customer['postal_code']); ?>" required>
                        </div>
                        <div class="search--field">
                            <label for="bank_account">Bankrekeningnummer</label>
                            <input type="text" id="bank_account" name="bank_account" maxlength="34" value="<?php echo htmlspecialchars($customer['bank_account']); ?>">
                        </div>
                        <?php if (!isLoggedIn()): ?>
                            <!-- option to create an account while booking -->
                            <label class="search--checkbox" for="create_account">
                                <input type="checkbox" id="create_account" name="create_account" <?php echo $createAccount ? 'checked' : ''; ?>>
                                Maak ook een account voor me aan
                            </label>
                            <div id="account_fields" class="booking--account" <?php echo $createAccount ? '' : 'hidden'; ?>>
                                <div class="search--field">
                                    <label for="password">Wachtwoord</label>
                                    <input type="password" id="password" name="password" maxlength="254">
                                </div>
                                <div class="search--field">
                                    <label for="password_confirm">Bevestig wachtwoord</label>
                                    <input type="password" id="password_confirm" name="password_confirm" maxlength="254">
                                </div>
                            </div>
                        <?php endif; ?>

                        <button class="house--book" type="submit">Reservering bevestigen</button>
                    </form>
                </section>
            </div>

            <script>
                // show the password fields only when the customer wants an account
                const accountCheckbox = document.getElementById('create_account');
                if (accountCheckbox) {
                    accountCheckbox.addEventListener('change', () => {
                        document.getElementById('account_fields').hidden = !accountCheckbox.checked;
                    });
                }

                const bookingForm = document.querySelector('.booking--form');
                if (bookingForm) {
                    bookingForm.addEventListener('submit', (event) => {
                        if (
                            bookingForm.dataset.recentBooking === 'true' &&
                            !window.confirm('Je hebt in het afgelopen uur al een huisje gereserveerd. Weet je zeker dat je nog een huisje wilt reserveren?')
                        ) {
                            event.preventDefault();
                        }
                    });
                }

                window.addEventListener('pageshow', (event) => {
                    if (event.persisted) {
                        window.location.reload();
                    }
                });
            </script>
        <?php endif; ?>
    </main>
    <?php require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/public/partials/footer.html"; ?>
</body>

</html>