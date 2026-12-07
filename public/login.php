<?php
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/database.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/auth.php";

if (isLoggedIn()) {
    header("Location: home.php");
    exit();
}

// success message after registration
if (isset($_GET['registered'])) {
    $notice = 'Account aangemaakt.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password']   ?? '';

    // self explanitory
    if ($email === '' || $email === null) {
        $errors[] = 'Je hebt geen email-adres ingevuld.';
    }
    if ($password === '' || $password === null) {
        $errors[] = 'Je hebt geen wachtwoord ingevuld.';
    }

    $statement = $pdo->prepare("SELECT * FROM `users` WHERE `email` = ?");
    $statement->execute([$email]);
    $user = $statement->fetch();

    if ($user && password_verify($password, $user['password'])) {
        // login successful
        session_regenerate_id(true);
        $_SESSION['user_id']    = $user['id'];
        $_SESSION['user_name']  = $user['name'];
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['user_role']  = $user['role'];
        header('Location: home.php');
        exit;
    } else {
        $errors[] = 'Ongeldige inloggegevens.';
    }
}
?>

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login</title>
    <link rel="stylesheet" type="text/css" href="/Eindexamen2026/public/css/stylesheet.css">
</head>

<body id="customerlogin--body" class="body">
    <?php require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/public/partials/header.php"; ?>

    <main id="login--body--main" class="main">
        <h1>Login Klant</h1>
        <?php if (isset($notice)): ?>
            <div class="notice">
                <p><?php echo htmlspecialchars($notice); ?></p>
            </div>
        <?php endif; ?>
        <div id="login--form">
            <form action="login.php" method="POST">
                <label for="email">Email:</label>
                <input type="email" id="email" name="email" required>

                <label for="password">Wachtwoord:</label>
                <input type="password" id="password" name="password" required>

                <button class="form--submit--button" type="submit">Log in</button>
            </form>
        </div>
        <p>Geen account? Maak er een aan!</p>
        <a href="register.php"><button>Maak een account aan</button></a>
    </main>

    <?php require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/public/partials/footer.html"; ?>
</body>