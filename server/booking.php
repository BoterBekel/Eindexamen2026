<?php
// Shared functions for searching and booking a house.
// Used by public/home.php (search) and public/booking.php (booking).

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

// add 'holiday' => true/false to every period
function addHolidayInfo(PDO $pdo, array $periods): array
{
    foreach ($periods as $index => $period) {
        $periods[$index]['holiday'] = isDuringSchoolHoliday($pdo, $period['start'], $period['end']);
    }
    return $periods;
}

// calculate the costs of a stay for a house type
// the discount is calculated per period: only periods outside the school holidays get a discount
function calculatePrice(string $houseType, array $periods, bool $hasPet, bool $hasPreference = false): array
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

    $rent       = $baseRent - $discount;
    $cleaning   = CLEANING_PRICES[$houseType] + ($hasPet ? PET_CLEANING_PRICE : 0);
    $preference = $hasPreference ? PREFERENCE_PRICE : 0;

    return [
        'base_rent'  => $baseRent,
        'discount'   => $discount,
        'rent'       => $rent,
        'cleaning'   => $cleaning,
        'preference' => $preference,
        'total'      => $rent + $cleaning + $preference,
    ];
}

// the name of a house type that the visitor sees (in the database it is T or W)
function houseTypeName(string $type): string
{
    $names = ['T' => 'Blokhut', 'W' => 'Stenen huis'];
    return $names[$type] ?? $type;
}

// the photo of a house type (in public/src/img)
function housePhoto(string $type): string
{
    $photos = ['T' => 'blokhut.webp', 'W' => 'stenen-huis.jpg'];
    return '/Eindexamen2026/public/src/img/' . ($photos[$type] ?? '');
}

// format an amount as euros, e.g. € 1.234,00
function formatMoney(float $amount): string
{
    return '€ ' . number_format($amount, 2, ',', '.');
}

// format a date in Dutch, e.g. vrijdag 15 januari 2027
function formatDate(DateTime $date): string
{
    $days   = [1 => 'maandag', 'dinsdag', 'woensdag', 'donderdag', 'vrijdag', 'zaterdag', 'zondag'];
    $months = [1 => 'januari', 'februari', 'maart', 'april', 'mei', 'juni', 'juli',
                    'augustus', 'september', 'oktober', 'november', 'december'];

    return $days[(int) $date->format('N')] . ' ' . $date->format('j') . ' '
        . $months[(int) $date->format('n')] . ' ' . $date->format('Y');
}

// ---------------------------------------------------------------------------
// Periods
// ---------------------------------------------------------------------------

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

// ---------------------------------------------------------------------------
// Search criteria and available houses
// ---------------------------------------------------------------------------

// check the search criteria, returns the errors and the periods of the stay
function checkSearchCriteria(string $arrival, string $departure, string $houseType, string $guests): array
{
    $errors  = [];
    $periods = [];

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
                $periods  = [];
                $errors[] = 'Deze periode kan niet geboekt worden. Je verblijf moet bestaan uit een week '
                    . '(vrijdag t/m vrijdag), midweek (maandag t/m vrijdag) of weekend (vrijdag t/m zondag), '
                    . 'of uit meerdere van deze periodes die op elkaar aansluiten.';
            }
        }
    }

    if (!in_array($houseType, ['all', 'T', 'W'], true)) {
        $errors[] = 'Kies een geldig soort huisje.';
    }

    if (!ctype_digit($guests) || (int) $guests < 1 || (int) $guests > 8) {
        $errors[] = 'Vul een aantal personen in tussen 1 en 8.';
    }

    return ['errors' => $errors, 'periods' => $periods];
}

// find the houses that are rentable, big enough and have no reservation in this period
// with $houseId you check if one specific house is available
function findAvailableHouses(PDO $pdo, string $arrival, string $departure, int $guests,
                             string $houseType, bool $hasPet, ?int $houseId = null): array
{
    // the number of persons depends on the beds: 1 per single bed, 2 per double bed
    $sql = "SELECT h.*, (h.single_beds + 2 * h.double_beds) AS capacity FROM Houses h
            WHERE h.is_rentable = TRUE
              AND (h.single_beds + 2 * h.double_beds) >= ?
              AND NOT EXISTS (
                  SELECT 1 FROM reservations r
                  WHERE r.house_id = h.id
                    AND r.status <> 'cancelled'
                    AND DATE(r.start_date) < ?
                    AND DATE(r.end_date) > ?
              )";
    $params = [$guests, $departure, $arrival];

    if ($houseType !== 'all') {
        $sql .= " AND h.type = ?";
        $params[] = $houseType;
    }

    // only houses where pets are allowed
    if ($hasPet) {
        $sql .= " AND h.pets_allowed = TRUE";
    }

    if ($houseId !== null) {
        $sql .= " AND h.id = ?";
        $params[] = $houseId;
    }

    $sql .= " ORDER BY h.type, h.house_number";

    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll();
}

// create a unique reservation number, e.g. RES261208482913
function createReservationNumber(PDO $pdo): string
{
    $statement = $pdo->prepare('SELECT COUNT(*) FROM reservations WHERE reservation_number = ?');
    do {
        $number = 'RES' . date('ymd') . random_int(100000, 999999);
        $statement->execute([$number]);
    } while ((int) $statement->fetchColumn() > 0);

    return $number;
}
