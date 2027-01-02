<?php

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';

$cases = json_decode(file_get_contents(__DIR__.'/guard-fallback.json'), true, flags: JSON_THROW_ON_ERROR);
$rows = [];
$hadEngineError = false;
foreach ($cases as $case) {
    $guard = new LastWord\Exchange\Guard();
    $text = $guard->strip($case['value']);
    $hadEngineError = $hadEngineError || preg_last_error() !== PREG_NO_ERROR;
    $count = method_exists($guard, 'findings')
        ? array_sum(array_column($guard->findings(), 'count'))
        : array_sum($guard->counts());
    $rows[] = ['name' => $case['name'], 'text' => $text, 'count' => $count];
}
echo json_encode(['rows' => $rows, 'hadEngineError' => $hadEngineError], JSON_THROW_ON_ERROR);
