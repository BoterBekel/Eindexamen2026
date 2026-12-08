<?php
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/database.php";
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/auth.php";
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Home</title>

    <link rel="stylesheet" type="text/css" href="/Eindexamen2026/public/css/stylesheet.css">
</head>

<body>
    <?php require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/public/partials/header.php"; ?>
    <main>
        <?php if (!isLoggedIn()): ?>
            <a href="login.php"><button>Login</button></a>
        <?php endif; ?>
        <?php
        if (isLoggedIn() && currentUser()['role'] === 'admin') {
            echo '<a href="/Eindexamen2026/public/beheerder"><button>Admin</button></a>';
        }
        ?>
    </main>
    <?php require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/public/partials/footer.html"; ?>
</body>

</html>