<header id="all--header">
    <ul>
        <li><a href="/Eindexamen2026/public/home.php">Home</a></li>
        <li><a href="/Eindexamen2026/public/login.php">Login</a></li>
        <li><?php if (isset($_SESSION['user_name'])) {
                echo htmlspecialchars($_SESSION['user_name']);
            } ?>
        </li>
        <li><?php if (isset($_SESSION['user_name'])) {
                echo '<a href="/Eindexamen2026/public/logout.php">Logout</a>';
            } ?>
        </li>
    </ul>
</header>