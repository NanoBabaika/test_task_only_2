<?php
require_once($_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php');

global $USER;
$USER->Authorize(2); 

// Вызываем  бэкенд-компонент
$APPLICATION->IncludeComponent(
    "local:cars.free.list",
    "",
    array()
);
