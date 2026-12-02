<?php
require_once __DIR__ . '/db.php';
jsonOut([
    'loggedIn' => !empty($_SESSION['user_id']),
    'role'     => $_SESSION['role'] ?? null,
    'name'     => $_SESSION['full_name'] ?? null,
]);