<?php
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/database.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/auth.php";

if (isLoggedIn()) {
    header("Location: home.php");
    exit();
}

$errors = [];
$name   = '';
$email  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name     = trim($_POST['name']     ?? '');
    $email    = trim($_POST['email']    ?? '');
    $password = $_POST['password']      ?? '';
    $confirm  = $_POST['password_confirm'] ?? '';
    $phone = $_POST['phone'] ?? '';
    $postal_code = $_POST['postal_code'] ?? '';
    $area = $_POST['area'] ?? '';
    $address = $_POST['address'] ?? '';

    if (empty($name)) {
        $errors[] = "Je hebt geen naam ingevuld.";
    }
    if (strlen($name) < 2) {
        $errors[] = "Je naam is te kort, minimaal 2 tekens.";
    }
    if (strlen($name) > 98) {
        $errors[] = "Je naam is te lang. Max 98 tekens.";
    }
    if (empty($email)) {
        $errors[] = "Je hebt geen email ingevuld.";
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Je hebt geen geldig emailadres ingevuld.";
    }
    if (empty($password)) {
        $errors[] = "Je hebt geen wachtwoord ingevuld.";
    }
    if (strlen($password) < 6) {
        $errors[] = "Je wachtwoord is te kort, minimaal 6 tekens.";
    }
    if ($confirm != $password) {
        $errors[] = "Je hebt niet hetzelfde wachtwoord ingevoerd.";
    }
    if (!empty($phone) && !preg_match('/^\+?[0-9]{7,15}$/', $phone)) {
        $errors[] = "Je hebt geen geldig telefoonnummer ingevuld.";
    }
    if (!empty($postal_code) && !preg_match('/^[1-9][0-9]{3}\s?[a-zA-Z]{2}$/', $postal_code)) {
        $errors[] = "Je hebt geen geldige postcode ingevuld.";
    }
    if (!empty($area) && strlen($area) > 100) {
        $errors[] = "Je woonplaats is te lang. Max 100 tekens.";
    }
    if (empty($area)) {
        $errors[] = "Je hebt geen woonplaats ingevuld.";
    }
    if (!empty($address) && strlen($address) > 200) {
        $errors[] = "Je adres is te lang. Max 200 tekens.";
    }
    if (empty($address)) {
        $errors[] = "Je hebt geen adres ingevuld.";
    }

    $statement = $pdo->prepare("SELECT * FROM `users` WHERE `email` LIKE ?");
    $statement->execute([$email]);

    if ($statement->fetch()) {
        $errors[] = "Deze email is al in gebruik.";
    }


    // slag de gebruiker alleen op als er geen fouten zijn
    $hashed = password_hash($password, PASSWORD_DEFAULT);
    if (empty($errors)) {
        try {
            $statement = $pdo->prepare(
                "INSERT INTO `users` (`name`, `email`, `password`, `phone`, `postal_code`, `area`, `bank_account_nr`)
        VALUES (?, ?, ?, ?, ?, ?, null);"
            );
            $statement->execute([$name, $email, $hashed, $phone, $postal_code, $address . ', ' . $area]);
            session_regenerate_id(true);
            $_SESSION['user_id']    = $pdo->lastInsertId();
            $_SESSION['user_name']  = $name;
            $_SESSION['user_email'] = $email;
            $_SESSION['user_role']  = 'customer';
            header("location: login.php?registered");
            exit();
        } catch (Exception $e) {
            echo "Something went wrong: " . $e;
        };
    }
}
?>

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Registreer</title>
    <link rel="stylesheet" type="text/css" href="/Eindexamen2026/public/css/stylesheet.css">
</head>

<body id="customerlogin--body" class="body">
    <?php require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/public/partials/header.php"; ?>

    <main id="login--body--main" class="main">
        <h1>Registreer Account</h1>
        <?php if (!empty($errors)): ?>
            <div class="errors">
                <?php foreach ($errors as $error): ?>
                    <p><?php echo htmlspecialchars($error); ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <div id="login--form">
            <form action="register.php" method="POST">
                <label for="name">Naam:</label>
                <input type="text" id="name" name="name" maxlength="98" value="<?php echo htmlspecialchars($name); ?>" required>

                <label for="email">Email:</label>
                <input type="email" id="email" name="email" maxlength="254" value="<?php echo htmlspecialchars($email); ?>" required>

                <label for="password">Wachtwoord:</label>
                <input type="password" id="password" name="password" maxlength="254" required>

                <label for="password_confirm">Bevestig Wachtwoord:</label>
                <input type="password" id="password_confirm" name="password_confirm" maxlength="254" required>

                <label for="phone">Telefoonnummer:</label>
                <input type="text" id="phone" name="phone" maxlength="15">

                <label for="postal_code">Postcode:</label>
                <input type="text" id="postal_code" name="postal_code" maxlength="10">

                <label for="area">Woonplaats:</label>
                <input type="text" id="area" name="area" maxlength="50">

                <label for="address">Adres:</label>
                <input type="text" id="address" name="address" maxlength="200">

                <button class=" form--submit--button" type="submit">Registreer</button>
            </form>
        </div>
        <p>Heb je al een account? Log dan in.</p>
        <a href="login.php"><button>Log in</button></a>
    </main>

    <?php require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/public/partials/footer.html"; ?>
</body>