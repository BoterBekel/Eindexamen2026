<?php
require_once $_SERVER["DOCUMENT_ROOT"] . "/proefexamen_SD_26/server/db/auth.php";

// Vernietig alle sessiedata
$_SESSION = [];
session_destroy();

header('Location: homepage.php');
exit;
