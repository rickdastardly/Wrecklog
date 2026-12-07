<?php
require __DIR__ . '/boot.php';
session_boot();
if (($_POST['csrf'] ?? '') === ($_SESSION['csrf'] ?? null)) {
    $_SESSION = [];
    session_destroy();
}
header('Location: ./');
