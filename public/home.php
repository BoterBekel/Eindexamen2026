<?php
// TEMPORARY: show PHP errors on screen instead of "HTTP ERROR 500" (remove when done)
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/database.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/auth.php";

require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/booking.php";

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

if ($isSearching) {
    $check   = checkSearchCriteria($arrival, $departure, $houseType, (string) $guests);
    $errors  = $check['errors'];
    $periods = $check['periods'];

    // only search when everything is filled in correctly
    if (empty($errors)) {
        $houses  = findAvailableHouses($pdo, $arrival, $departure, (int) $guests, $houseType, $hasPet);
        $periods = addHolidayInfo($pdo, $periods);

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

<body class="body home--background">
    <?php require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/public/partials/header.php"; ?>
    <main class="search--main">
        <!-- the login button is in the header, only admins and house owners get an extra button here -->
        <?php if (isLoggedIn() && currentUser()['role'] === 'admin'): ?>
            <div class="search--account">
                <a href="/Eindexamen2026/public/beheerder"><button>Admin</button></a>
            </div>
        <?php elseif (isLoggedIn() && currentUser()['role'] === 'owner'): ?>
            <div class="search--account">
                <a href="/Eindexamen2026/public/eigenaar"><button>Mijn Huis</button></a>
            </div>
        <?php elseif (isLoggedIn() && currentUser()['role'] === 'customer'): ?>
            <div class="search--account">
                <a href="/Eindexamen2026/public/account"><button>Mijn Account</button></a>
            </div>
        <?php endif; ?>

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
                        <option value="T" <?php echo $houseType === 'T' ? 'selected' : ''; ?>>Blokhut</option>
                        <option value="W" <?php echo $houseType === 'W' ? 'selected' : ''; ?>>Stenen huis</option>
                    </select>
                </div>

                <div class="search--field">
                    <label for="guests">Aantal personen</label>
                    <input type="number" id="guests" name="guests" min="1" value="<?php echo htmlspecialchars($guests); ?>" required>
                </div>

                <button class="search--button" type="submit">Zoeken</button>

                <label class="search--checkbox" for="has_pet">
                    <input type="checkbox" id="has_pet" name="has_pet" <?php echo $hasPet ? 'checked' : ''; ?>>
                    Ik neem een huisdier mee
                </label>
            </form>
            <p class="search--hint">
                Boeken kan voor een week (vrijdag t/m vrijdag), een midweek (maandag t/m vrijdag) of een weekend (vrijdag t/m zondag).
                <br>Je kunt ook meerdere periodes achter elkaar boeken, tot maximaal een maand.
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
                            <h3><?php
                                if ($group['type'] == 'T') {
                                    echo 'Blokhut';
                                } elseif ($group['type'] == 'W') {
                                    echo 'Stenen huis';
                                } else {
                                    echo htmlspecialchars($group['type']);
                                }
                                ?> voor <?php echo htmlspecialchars($group['capacity']); ?> personen</h3>
                            <p><?php echo htmlspecialchars($group['double_beds']); ?> tweepersoonsbed(den), <?php echo htmlspecialchars($group['single_beds']); ?> eenpersoonsbed(den)</p>
                            <p><?php echo $group['pets_allowed'] ? 'Huisdieren toegestaan' : 'Geen huisdieren'; ?></p>
                            <p class="house--available"><?php echo count($group['houses']); ?> beschikbaar</p>

                            <!-- choose a specific house (preference costs) and go to the booking page -->
                            <form class="house--form" action="booking.php" method="GET">
                                <input type="hidden" name="arrival" value="<?php echo htmlspecialchars($arrival); ?>">
                                <input type="hidden" name="departure" value="<?php echo htmlspecialchars($departure); ?>">
                                <input type="hidden" name="guests" value="<?php echo htmlspecialchars($guests); ?>">
                                <?php if ($hasPet): ?>
                                    <input type="hidden" name="has_pet" value="on">
                                <?php endif; ?>
                                <!-- used when there is no preference: the first available house of this group -->
                                <input type="hidden" name="default_house_id" value="<?php echo htmlspecialchars($group['houses'][0]['id']); ?>">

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

                                <button class="house--book" type="submit">Boeken</button>
                            </form>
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
            dateFormat: 'Y-m-d', // the value that is sent to PHP
            altInput: true, // show a readable date to the user
            altFormat: 'D j F Y', // e.g. vr 11 december 2026
            disableMobile: true, // always use flatpickr, also on phones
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
                    '€ ' + total.toLocaleString('nl-NL', {
                        minimumFractionDigits: 2,
                        maximumFractionDigits: 2
                    });
            });
        });
    </script>
    <?php require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/public/partials/footer.html"; ?>
</body>

</html>