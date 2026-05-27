<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

use Bitrix\Main\Loader;
use Bitrix\Highloadblock\HighloadBlockTable;
use Bitrix\Main\Type\DateTime;

if (!Loader::includeModule('iblock') || !Loader::includeModule('highloadblock')) {
    $arResult['ERROR'] = 'Модули iblock или highloadblock не установлены';
    echo json_encode($arResult, JSON_UNESCAPED_UNICODE);
    return;
}

global $USER;

if (!$USER->IsAuthorized()) {
    $arResult['ERROR'] = 'Сотрудник не авторизован';
    echo json_encode($arResult, JSON_UNESCAPED_UNICODE);
    return;
}

$dateStartRaw = trim($_GET['date_start']);
$dateEndRaw   = trim($_GET['date_end']);
$mode         = trim($_GET['mode']) === 'busy' ? 'busy' : 'free';

if (empty($dateStartRaw) || empty($dateEndRaw)) {
    $arResult['ERROR'] = 'Не указаны параметры времени поездки';
    echo json_encode($arResult, JSON_UNESCAPED_UNICODE);
    return;
}

try {
    $dateStart = new DateTime($dateStartRaw);
    $dateEnd   = new DateTime($dateEndRaw);
} catch (\Exception $e) {
    $arResult['ERROR'] = 'Неверный формат даты';
    echo json_encode($arResult, JSON_UNESCAPED_UNICODE);
    return;
}

// --- 1. Должность и разрешённые категории ---
$currentUserId = $USER->GetID();
$positionId = 0;

$userData = \Bitrix\Main\UserTable::getList([
    'filter' => ['=ID' => $currentUserId],
    'select' => ['UF_POSITION_ID'],
])->fetch();

if (!empty($userData['UF_POSITION_ID'])) {
    $positionId = (int)$userData['UF_POSITION_ID'];
}

if (empty($positionId)) {
    $arResult['ERROR'] = 'В профиле сотрудника не указана должность';
    echo json_encode($arResult, JSON_UNESCAPED_UNICODE);
    return;
}

// HL-блок должностей
$hlblockPositions = HighloadBlockTable::getList([
    'filter' => ['TABLE_NAME' => 'u_user_positions_var2'],
])->fetch();

if (!$hlblockPositions) {
    $arResult['ERROR'] = 'HL-блок должностей не найден';
    echo json_encode($arResult, JSON_UNESCAPED_UNICODE);
    return;
}

$entityPositions = HighloadBlockTable::compileEntity($hlblockPositions);
$entityDataClassPositions = $entityPositions->getDataClass();

$dbPosition = $entityDataClassPositions::getList([
    'filter' => ['ID' => $positionId],
    'select' => ['UF_COMFORT_ID'],
])->fetch();

if (empty($dbPosition)) {
    $arResult['ERROR'] = "Должность с ID {$positionId} не найдена";
    echo json_encode($arResult, JSON_UNESCAPED_UNICODE);
    return;
}

$allowedComfortCategories = [];
if (!empty($dbPosition['UF_COMFORT_ID'])) {
    $raw = $dbPosition['UF_COMFORT_ID'];
    if (is_array($raw)) {
        $values = $raw;
    } else {
        $raw = (string)$raw;
        if (mb_strpos($raw, '/') !== false) {
            $values = explode('/', $raw);
        } elseif (mb_strpos($raw, ',') !== false) {
            $values = explode(',', $raw);
        } else {
            $values = [$raw];
        }
    }
    $allowedComfortCategories = array_map('intval', $values);
    $allowedComfortCategories = array_filter($allowedComfortCategories, function ($v) {
        return $v > 0;
    });
}

if (empty($allowedComfortCategories)) {
    $arResult['ERROR'] = 'Для вашей должности не настроены доступы к категориям комфорта';
    echo json_encode($arResult, JSON_UNESCAPED_UNICODE);
    return;
}

// --- 2. Занятые автомобили ---
$hlblockBookings = HighloadBlockTable::getList([
    'filter' => ['TABLE_NAME' => 'u_car_bookings'],
])->fetch();

$busyCarIds = [];
if ($hlblockBookings) {
    $entityBookings = HighloadBlockTable::compileEntity($hlblockBookings);
    $entityDataClassBookings = $entityBookings->getDataClass();

    $dbBookings = $entityDataClassBookings::getList([
        'filter' => [
            '<UF_DATE_START' => $dateEnd,
            '>UF_DATE_END'   => $dateStart,
        ],
        'select' => ['UF_CAR_ID'],
    ]);

    while ($arBooking = $dbBookings->fetch()) {
        $busyCarIds[] = (int)$arBooking['UF_CAR_ID'];
    }
    $busyCarIds = array_unique($busyCarIds);
}

// --- 3. Выборка автомобилей ---
$arFilter = [
    'IBLOCK_ID' => 7,
    'ACTIVE'    => 'Y',
];

if ($mode === 'busy') {
    if (!empty($busyCarIds)) {
        $arFilter['=ID'] = $busyCarIds;
    } else {
        $arResult['CARS'] = [];
        echo json_encode($arResult, JSON_UNESCAPED_UNICODE);
        return;
    }
} else {
    if (!empty($busyCarIds)) {
        $arFilter['!ID'] = $busyCarIds;
    }
}

$dbCars = CIBlockElement::GetList(
    ['SORT' => 'ASC'],
    $arFilter,
    false,
    false,
    ['ID', 'NAME']
);

$carList = [];
while ($arCar = $dbCars->Fetch()) {
    $carList[$arCar['ID']] = $arCar;
}

if (empty($carList)) {
    $arResult['CARS'] = [];
    $arResult['MESSAGE'] = 'Нет автомобилей, соответствующих условиям';
    echo json_encode($arResult, JSON_UNESCAPED_UNICODE);
    return;
}

// --- 4. Свойства автомобилей ---
$arProps = [];
CIBlockElement::GetPropertyValuesArray(
    $arProps,
    7,
    ['ID' => array_keys($carList)],
    ['CODE' => ['CAR_NUMBER', 'DRIVER_NAME', 'COMFORT_CATEGORY']]
);

// --- 5. Кеш названий категорий (из инфоблока «Категории комфорта») ---
$categoryNames = [];
$arResult['CARS'] = [];

foreach ($carList as $carId => $arCar) {
    $carProps = $arProps[$carId] ?? [];

    $driver = '';
    if (!empty($carProps['DRIVER_NAME']['VALUE'])) {
        $driver = trim($carProps['DRIVER_NAME']['VALUE']);
    }

    $number = '';
    if (!empty($carProps['CAR_NUMBER']['VALUE'])) {
        $number = trim($carProps['CAR_NUMBER']['VALUE']);
    }

    $categoryId = null;
    $categoryName = '';
    if (!empty($carProps['COMFORT_CATEGORY']['VALUE'])) {
        $categoryId = (int)$carProps['COMFORT_CATEGORY']['VALUE'];
        if (!isset($categoryNames[$categoryId])) {
            $resCat = CIBlockElement::GetByID($categoryId);
            if ($catElement = $resCat->GetNext()) {
                $categoryNames[$categoryId] = $catElement['NAME'];
            } else {
                $categoryNames[$categoryId] = 'Категория #' . $categoryId;
            }
        }
        $categoryName = $categoryNames[$categoryId];
    }

    if ($categoryId <= 0) {
        continue;
    }

    if ($mode !== 'busy' && !in_array($categoryId, $allowedComfortCategories)) {
        continue;
    }

    $arResult['CARS'][] = [
        'ID'               => $carId,
        'MODEL'            => $arCar['NAME'],
        'COMFORT_CATEGORY' => $categoryName,
        'DRIVER'           => $driver,
        'NUMBER'           => $number,
    ];
}

if (empty($arResult['CARS'])) {
    $arResult['MESSAGE'] = $mode === 'busy'
        ? 'Нет занятых автомобилей на указанное время.'
        : 'Нет доступных автомобилей для вашей должности на указанное время.';
}
 
echo json_encode($arResult, JSON_UNESCAPED_UNICODE);