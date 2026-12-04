<?php
require_once __DIR__ . '/db.php';
jsonOut(['token' => $_SESSION['csrf']]);
//lala