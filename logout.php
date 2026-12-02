<?php
require 'config.php';
$_SESSION = [];
session_unset();
session_regenerate_id(true);
session_destroy();
header("Location: login.php");
exit;