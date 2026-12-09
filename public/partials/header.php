<header id="all--header">
    <nav class="header--inner">
        <ul class="header--links">
            <li><a href="/Eindexamen2026/public/home.php">Home</a></li>
        </ul>
        <a class="header--title" href="/Eindexamen2026/public/home.php">Vakantiepark Waterland</a>
        <ul class="header--links">
            <?php if (isset($_SESSION['user_name'])): ?>
                <li class="header--user"><?php echo htmlspecialchars($_SESSION['user_name']); ?></li>
                <li><a class="header--button" href="/Eindexamen2026/public/logout.php">Log Uit</a></li>
            <?php else: ?>
                <li><a class="header--button" href="/Eindexamen2026/public/login.php">Log In</a></li>
            <?php endif; ?>
        </ul>
    </nav>
</header>