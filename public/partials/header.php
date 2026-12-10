<header id="all--header">
    <nav class="header--inner" id="header--nav">
        <ul class="header--links" id="header--home">
            <li><a href="/Eindexamen2026/public/home.php">Home</a></li>
        </ul>
        <a class="header--title" href="/Eindexamen2026/public/home.php">Vakantiepark Waterland</a>
        <ul class="header--links">
            <?php if (isset($_SESSION['user_name'])): ?>
                <li class="header--user"><?php echo htmlspecialchars($_SESSION['user_name']); ?></li>
                <li><a class="header--button" href="/Eindexamen2026/public/logout.php">Log uit</a></li>
            <?php else: ?>
                <li><a class="header--button" href="/Eindexamen2026/public/login.php">Log in</a></li>
            <?php endif; ?>
        </ul>
    </nav>
</header>