<?php
require_once __DIR__ . '/db.php';
$u = $_GET['u'] ?? '';
if (!preg_match('/^[A-Za-z][A-Za-z0-9]{6,16}$/', $u)) jsonOut(['available' => false]);
$s = getDb()->prepare('SELECT 1 FROM users WHERE username = ?');
$s->execute([$u]);
jsonOut(['available' => !$s->fetch()]);//lala