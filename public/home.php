<?php
// TEMPORARY: show PHP errors on screen instead of "HTTP ERROR 500" (remove when done)
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/database.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/auth.php";

// ---------------------------------------------------------------------------
// Prices
// ---------------------------------------------------------------------------

// fixed rent prices per house type and period
const RENT_PRICES = [
    'T' => ['week' => 500, 'midweek' => 400, 'weekend' => 150],
    'W' => ['week' => 700, 'midweek' => 550, 'weekend' => 200],
];

// cleaning costs per house type
const CLEANING_PRICES = ['T' => 30, 'W' => 50];

// extra cleaning costs when bringing a pet
const PET_CLEANING_PRICE = 20;

// extra costs when choosing a specific house
const PREFERENCE_PRICE = 30;

// discount on the rent (not on the extra costs) for a period outside the school holidays
const OFF_SEASON_DISCOUNT = 0.40;

// check if (a part of) a period falls within a school holiday
// the last day (departure) does not count as a night
function isDuringSchoolHoliday(PDO $pdo, DateTime $start, DateTime $end): bool
{
    $statement = $pdo->prepare('SELECT COUNT(*) FROM vacation_days WHERE start_date < ? AND end_date >= ?');
    $statement->execute([$end->format('Y-m-d'), $start->format('Y-m-d')]);
    return (int) $statement->fetchColumn() > 0;
}

// calculate the costs of a stay for a house type
// the discount is calculated per period: only periods outside the school holidays get a discount
function calculatePrice(string $houseType, array $periods, bool $hasPet): array
{
    $baseRent = 0;
    $discount = 0;

    foreach ($periods as $period) {
        $periodRent = RENT_PRICES[$houseType][$period['type']];
        $baseRent += $periodRent;

        if (!$period['holiday']) {
            $discount += $periodRent * OFF_SEASON_DISCOUNT;
        }
    }

    $rent     = $baseRent - $discount;
    $cleaning = CLEANING_PRICES[$houseType] + ($hasPet ? PET_CLEANING_PRICE : 0);

    return [
        'base_rent' => $baseRent,
        'discount'  => $discount,
        'rent'      => $rent,
        'cleaning'  => $cleaning,
        'total'     => $rent + $cleaning,
    ];
}

// format an amount as euros, e.g. € 1.234,00
function formatMoney(float $amount): string
{
    return '€ ' . number_format($amount, 2, ',', '.');
}

// ---------------------------------------------------------------------------
// Search function
// ---------------------------------------------------------------------------

// read the search criteria from the URL (GET), so the form keeps its values
$arrival   = $_GET['arrival'] ?? '';
$departure = $_GET['departure'] ?? '';
$houseType = $_GET['house_type'] ?? 'all';
$guests    = $_GET['guests'] ?? '2';
$hasPet    = isset($_GET['has_pet']);

$isSearching = isset($_GET['arrival']);
$errors      = [];
$houses      = [];
$periods     = [];
$houseGroups = [];

// split a stay into periods that follow each other:
// optionally a midweek (monday - friday), then weeks (friday - friday),
// then optionally a weekend (friday - sunday) at the end.
// returns a list of periods (type, start, end), or null when the stay can't be split into these periods
function getStayPeriods(DateTime $arrival, DateTime $departure): ?array
{
    $periods = [];
    $current = clone $arrival;

    // a stay that starts on monday begins with a midweek
    if ((int) $current->format('N') === 1) {
        $periods[] = ['type' => 'midweek', 'start' => clone $current, 'end' => (clone $current)->modify('+4 days')];
        $current->modify('+4 days');
    }

    // all other periods start on a friday
    if ($current < $departure && (int) $current->format('N') !== 5) {
        return null;
    }

    while ($current < $departure) {
        $nightsLeft = (int) $current->diff($departure)->format('%a');

        if ($nightsLeft >= 7) {
            $periods[] = ['type' => 'week', 'start' => clone $current, 'end' => (clone $current)->modify('+7 days')];
            $current->modify('+7 days');
        } elseif ($nightsLeft === 2) {
            $periods[] = ['type' => 'weekend', 'start' => clone $current, 'end' => (clone $current)->modify('+2 days')];
            $current->modify('+2 days');
        } else {
            return null;
        }
    }

    // the departure has to be exactly at the end of the last period
    if ($current != $departure || empty($periods)) {
        return null;
    }

    return $periods;
}

// make a readable text of the periods, e.g. "1 midweek + 2 weken + 1 weekend"
function describePeriods(array $periods): string
{
    $counts = array_count_values(array_column($periods, 'type'));
    $parts  = [];

    if (isset($counts['midweek'])) {
        $parts[] = $counts['midweek'] . ' midweek';
    }
    if (isset($counts['week'])) {
        $parts[] = $counts['week'] . ($counts['week'] === 1 ? ' week' : ' weken');
    }
    if (isset($counts['weekend'])) {
        $parts[] = $counts['weekend'] . ' weekend';
    }

    return implode(' + ', $parts);
}

if ($isSearching) {
    $arrivalDate   = DateTime::createFromFormat('!Y-m-d', $arrival);
    $departureDate = DateTime::createFromFormat('!Y-m-d', $departure);
    $today         = new DateTime('today');

    if (!$arrivalDate) {
        $errors[] = 'Vul een geldige aankomstdatum in.';
    }
    if (!$departureDate) {
        $errors[] = 'Vul een geldige vertrekdatum in.';
    }

    if ($arrivalDate && $departureDate) {
        // a stay can be at most one month long
        $maxDeparture = (clone $arrivalDate)->modify('+1 month');

        if ($arrivalDate <= $today) {
            $errors[] = 'De aankomstdatum moet in de toekomst liggen.';
        } elseif ($departureDate <= $arrivalDate) {
            $errors[] = 'De vertrekdatum moet na de aankomstdatum liggen.';
        } elseif ($departureDate > $maxDeparture) {
            $errors[] = 'Je kunt maximaal een maand achter elkaar huren.';
        } else {
            $periods = getStayPeriods($arrivalDate, $departureDate);
            if ($periods === null) {
                $errors[] = 'Deze periode kan niet geboekt worden. Je verblijf moet bestaan uit een week '
                    . '(vrijdag t/m vrijdag), midweek (maandag t/m vrijdag) of weekend (vrijdag t/m zondag), '
                    . 'of uit meerdere van deze periodes die op elkaar aansluiten.';
            }
        }
    }

    if (!in_array($houseType, ['all', 'T', 'W'], true)) {
        $errors[] = 'Kies een geldig soort huisje.';
    }

    if (!ctype_digit((string) $guests) || (int) $guests < 1 || (int) $guests > 8) {
        $errors[] = 'Vul een aantal personen in tussen 1 en 8.';
    }

    // only search when everything is filled in correctly
    if (empty($errors)) {
        // houses that are rentable, big enough and have no reservation in this period
        $sql = "SELECT * FROM Houses h
                WHERE h.is_rentable = TRUE
                  AND h.capacity >= ?
                  AND NOT EXISTS (
                      SELECT 1 FROM reservations r
                      WHERE r.house_id = h.id
                        AND r.status <> 'cancelled'
                        AND DATE(r.start_date) < ?
                        AND DATE(r.end_date) > ?
                  )";
        $params = [(int) $guests, $departure, $arrival];

        if ($houseType !== 'all') {
            $sql .= " AND h.type = ?";
            $params[] = $houseType;
        }

        // only houses where pets are allowed
        if ($hasPet) {
            $sql .= " AND h.pets_allowed = TRUE";
        }

        $sql .= " ORDER BY h.type, h.house_number";

        $statement = $pdo->prepare($sql);
        $statement->execute($params);
        $houses = $statement->fetchAll();

        // check for every period if it falls within a school holiday
        foreach ($periods as $index => $period) {
            $periods[$index]['holiday'] = isDuringSchoolHoliday($pdo, $period['start'], $period['end']);
        }

        // show houses that are the same as one group, with a dropdown to choose a specific house
        foreach ($houses as $house) {
            $key = $house['type'] . '-' . $house['capacity'] . '-' . $house['pets_allowed']
                . '-' . $house['double_beds'] . '-' . $house['single_beds'];

            if (!isset($houseGroups[$key])) {
                $houseGroups[$key] = [
                    'type'         => $house['type'],
                    'capacity'     => $house['capacity'],
                    'pets_allowed' => $house['pets_allowed'],
                    'double_beds'  => $house['double_beds'],
                    'single_beds'  => $house['single_beds'],
                    'price'        => calculatePrice($house['type'], $periods, $hasPet),
                    'houses'       => [],
                ];
            }
            $houseGroups[$key]['houses'][] = $house;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Home</title>

    <!-- flatpickr: date picker library -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.css">
    <link rel="stylesheet" type="text/css" href="/Eindexamen2026/public/css/stylesheet.css">
</head>

<body class="body">
    <?php require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/public/partials/header.php"; ?>
    <main class="search--main">
        <div class="search--account">
            <?php if (!isLoggedIn()): ?>
                <a href="login.php"><button>Login</button></a>
            <?php endif; ?>
            <?php
            if (isLoggedIn() && currentUser()['role'] === 'admin') {
                echo '<a href="/Eindexamen2026/public/beheerder"><button>Admin</button></a>';
            }
            ?>
        </div>

        <!-- search form -->
        <section id="search" class="search--panel">
            <h1>Zoek een vakantiehuisje</h1>
            <form class="search--form" action="home.php" method="GET">
                <div class="search--field">
                    <label for="arrival">Aankomst</label>
                    <input type="text" id="arrival" name="arrival" placeholder="Kies een datum" value="<?php echo htmlspecialchars($arrival); ?>" required>
                </div>

                <div class="search--field">
                    <label for="departure">Vertrek</label>
                    <input type="text" id="departure" name="departure" placeholder="Kies een datum" value="<?php echo htmlspecialchars($departure); ?>" required>
                </div>

                <div class="search--field">
                    <label for="house_type">Soort huisje</label>
                    <select id="house_type" name="house_type">
                        <option value="all" <?php echo $houseType === 'all' ? 'selected' : ''; ?>>Geen voorkeur</option>
                        <option value="T" <?php echo $houseType === 'T' ? 'selected' : ''; ?>>T-huis</option>
                        <option value="W" <?php echo $houseType === 'W' ? 'selected' : ''; ?>>W-huis</option>
                    </select>
                </div>

                <div class="search--field">
                    <label for="guests">Aantal personen</label>
                    <input type="number" id="guests" name="guests" min="1" max="8" value="<?php echo htmlspecialchars($guests); ?>" required>
                </div>

                <button class="search--button" type="submit">Zoeken</button>

                <label class="search--checkbox" for="has_pet">
                    <input type="checkbox" id="has_pet" name="has_pet" <?php echo $hasPet ? 'checked' : ''; ?>>
                    Ik neem een huisdier mee
                </label>
            </form>
            <p class="search--hint">
                <span class="calendar--legend"></span> = mogelijke aankomst- of vertrekdag.
                Boeken kan voor een week (vrijdag t/m vrijdag), een midweek (maandag t/m vrijdag) of een weekend (vrijdag t/m zondag).
                Je kunt ook meerdere periodes achter elkaar boeken, tot maximaal een maand.
            </p>

            <?php if (!empty($errors)): ?>
                <div class="search--errors">
                    <?php foreach ($errors as $error): ?>
                        <p><?php echo htmlspecialchars($error); ?></p>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <!-- search results -->
        <?php if ($isSearching && empty($errors)): ?>
            <section id="results" class="search--panel">
                <h2><?php echo count($houses); ?> beschikbare huisjes <span class="search--badge"><?php echo htmlspecialchars(describePeriods($periods)); ?></span></h2>

                <?php if (empty($houses)): ?>
                    <p>Er zijn geen huisjes beschikbaar met deze zoekcriteria. Pas je zoekopdracht aan.</p>
                <?php endif; ?>

                <div class="house--list">
                    <?php foreach ($houseGroups as $group): ?>
                        <article class="house--card" data-total="<?php echo $group['price']['total']; ?>">
                            <span class="house--type house--type-<?php echo htmlspecialchars($group['type']); ?>"><?php echo htmlspecialchars($group['type']); ?>-huis</span>
                            <h3><?php echo htmlspecialchars($group['type']); ?>-huis voor <?php echo htmlspecialchars($group['capacity']); ?> personen</h3>
                            <p><?php echo htmlspecialchars($group['double_beds']); ?> tweepersoonsbed(den), <?php echo htmlspecialchars($group['single_beds']); ?> eenpersoonsbed(den)</p>
                            <p><?php echo $group['pets_allowed'] ? 'Huisdieren toegestaan' : 'Geen huisdieren'; ?></p>
                            <p class="house--available"><?php echo count($group['houses']); ?> beschikbaar</p>

                            <!-- choose a specific house (preference costs) -->
                            <label class="house--choice">Huisje
                                <select class="house--select" name="house_id">
                                    <option value="">Geen voorkeur</option>
                                    <?php foreach ($group['houses'] as $house): ?>
                                        <option value="<?php echo htmlspecialchars($house['id']); ?>">
                                            Huisje <?php echo htmlspecialchars($house['house_number']); ?> (+ <?php echo formatMoney(PREFERENCE_PRICE); ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </label>

                            <!-- price overview -->
                            <table class="house--price">
                                <tr>
                                    <td>Huurkosten</td>
                                    <td><?php echo formatMoney($group['price']['base_rent']); ?></td>
                                </tr>
                                <?php if ($group['price']['discount'] > 0): ?>
                                    <tr class="house--discount">
                                        <td>Korting buiten schoolvakantie</td>
                                        <td>- <?php echo formatMoney($group['price']['discount']); ?></td>
                                    </tr>
                                <?php endif; ?>
                                <tr>
                                    <td>Schoonmaakkosten<?php echo $hasPet ? ' (incl. huisdier)' : ''; ?></td>
                                    <td><?php echo formatMoney($group['price']['cleaning']); ?></td>
                                </tr>
                                <tr class="house--preference" hidden>
                                    <td>Voorkeurskosten</td>
                                    <td><?php echo formatMoney(PREFERENCE_PRICE); ?></td>
                                </tr>
                                <tr class="house--total">
                                    <td>Totaal</td>
                                    <td class="house--total-amount"><?php echo formatMoney($group['price']['total']); ?></td>
                                </tr>
                            </table>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>
    </main>

    <!-- flatpickr with dutch language -->
    <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/l10n/nl.js"></script>
    <script>
        // --- date helpers ---
        function addDays(date, days) {
            const result = new Date(date);
            result.setDate(result.getDate() + days);
            return result;
        }

        function daysBetween(from, to) {
            return Math.round((to - from) / 86400000);
        }

        function today() {
            const now = new Date();
            return new Date(now.getFullYear(), now.getMonth(), now.getDate());
        }

        // --- booking rules (the same rules as in PHP) ---

        // you can arrive on a monday (midweek) or a friday (week / weekend), not today or in the past
        function isValidArrival(date) {
            return date > today() && (date.getDay() === 1 || date.getDay() === 5);
        }

        // check if arrival - departure can be split into periods that follow each other:
        // optionally a midweek, then weeks, then optionally a weekend, at most one month
        function isValidStay(arrival, departure) {
            if (!arrival || !departure || departure <= arrival) {
                return false;
            }

            const maxDeparture = new Date(arrival);
            maxDeparture.setMonth(maxDeparture.getMonth() + 1);
            if (departure > maxDeparture) {
                return false;
            }

            let current = new Date(arrival);
            if (current.getDay() === 1) {
                current = addDays(current, 4); // midweek: monday - friday
            }
            if (current < departure && current.getDay() !== 5) {
                return false;
            }

            while (current < departure) {
                const nightsLeft = daysBetween(current, departure);
                if (nightsLeft >= 7) {
                    current = addDays(current, 7); // week: friday - friday
                } else if (nightsLeft === 2) {
                    current = addDays(current, 2); // weekend: friday - sunday
                } else {
                    return false;
                }
            }

            return current.getTime() === departure.getTime();
        }

        // the chosen arrival date (or undefined)
        function getArrival() {
            return arrivalPicker.selectedDates[0];
        }

        // settings that both date pickers share
        const pickerSettings = {
            locale: 'nl',
            dateFormat: 'Y-m-d',  // the value that is sent to PHP
            altInput: true,       // show a readable date to the user
            altFormat: 'D j F Y', // e.g. vr 11 december 2026
            disableMobile: true,  // always use flatpickr, also on phones
        };

        // --- arrival: only mondays and fridays can be chosen ---
        const arrivalPicker = flatpickr('#arrival', {
            ...pickerSettings,
            enable: [date => isValidArrival(date)],

            // give the days that can be chosen a highlight
            onDayCreate: (selectedDates, dateString, picker, dayElement) => {
                if (isValidArrival(dayElement.dateObj)) {
                    dayElement.classList.add('is-available');
                }
            },

            // after choosing an arrival, go straight to the departure
            onChange: () => {
                const departure = departurePicker.selectedDates[0];
                if (departure && !isValidStay(getArrival(), departure)) {
                    departurePicker.clear();
                }
                departurePicker.set('enable', [date => isValidStay(getArrival(), date)]);
                departurePicker.jumpToDate(getArrival());
                departurePicker.open();
            },
        });

        // --- departure: only days that fit with the arrival can be chosen ---
        const departurePicker = flatpickr('#departure', {
            ...pickerSettings,
            enable: [date => isValidStay(getArrival(), date)],

            onDayCreate: (selectedDates, dateString, picker, dayElement) => {
                const date = dayElement.dateObj;
                const arrival = getArrival();
                const departure = selectedDates[0];

                if (isValidStay(arrival, date)) {
                    dayElement.classList.add('is-available');
                }
                // light color for the days of the stay
                if (arrival && departure && date > arrival && date < departure) {
                    dayElement.classList.add('is-in-stay');
                }
            },

            // open at the month of the arrival
            onOpen: (selectedDates, dateString, picker) => {
                if (!selectedDates.length && getArrival()) {
                    picker.jumpToDate(getArrival());
                }
            },
        });

        // --- preference costs: update the price when a specific house is chosen ---
        const preferencePrice = <?php echo PREFERENCE_PRICE; ?>;

        document.querySelectorAll('.house--card').forEach(card => {
            const select = card.querySelector('.house--select');
            select.addEventListener('change', () => {
                const hasPreference = select.value !== '';
                const total = Number(card.dataset.total) + (hasPreference ? preferencePrice : 0);

                card.querySelector('.house--preference').hidden = !hasPreference;
                card.querySelector('.house--total-amount').textContent =
                    '€ ' + total.toLocaleString('nl-NL', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            });
        });
    </script>
    <?php require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/public/partials/footer.html"; ?>
</body>

</html>
