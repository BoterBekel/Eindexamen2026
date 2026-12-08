<?php
require_once $_SERVER["DOCUMENT_ROOT"] . "/Eindexamen2026/server/db/auth.php";

// Vernietig alle sessiedata
$_SESSION = [];
session_destroy();

header('Location: home.php');
exit;
