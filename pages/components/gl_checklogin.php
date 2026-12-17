<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if(empty($_SESSION["logged_in_user"]["record_id"])){
    header("location:". $module->geturl("pages/login.php", true, true));
    exit;
}
