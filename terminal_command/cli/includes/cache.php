<?php
declare(strict_types=1);

use Simp\Pindrop\Caching\Cache;

return [
    'cache:clear' => 'wipeCacheComplete',
    'cache:add' => 'manualAddCacheContext',
    'cache:get' => 'manualGetContext',
];

function cache(): Cache
{
    $cache = getAppContainer()->get(Cache::class);
    return $cache;
}

function wipeCacheComplete(\CLIPrinter $printer, ...$values)
{
    $cache = cache();

    $printer->printLine(PHP_EOL);

    if ($cache->clear()) {

        $printer->printLine("Cache cleared completely!.", GREEN);
        $printer->printLine(PHP_EOL);
        return;
    }


    $printer->printLine("No cache to clear.", YELLOW);
    $printer->printLine(PHP_EOL);
}

function manualAddCacheContext(\CLIPrinter $printer, ...$values)
{
    $cache = cache();

    $arguments = $values[1] ?? [];

    $age = -1;
    $name = "";

    $flagDataFound = false;
    $namefound = false;

    foreach ($arguments as $argument) {

        if ($argument === '--data') {
            $flagDataFound = true;
            continue;
        }

        if ($flagDataFound && $namefound === false) {
            throw new \Exception("Miss match command you should pass args like name=tag name here age=number of days here --data
             NOTE after --data flag any arg passed will be data to be cached use | between values if need to be cached as array");
        }

        if (str_starts_with($argument, "name") && $flagDataFound === false) {
            $list = explode("=", $argument);

            if (count($list) === 2) {
                $name = trim($list[1]);
                $namefound = true;
            } else {
                throw new \Exception("name is not valid. suppose to be 'name=your tag name here'");
            }
        }

        if (str_starts_with($argument, 'age') && $flagDataFound === false) {
            $list = explode("=", $argument);
            if (count($list) === 2) {
                $age = (int) $list[1];
            } else {
                throw new \Exception("Age is not valid. suppose to be 'age=2 where 2 is number of days'");
            }
        }
    }

    $subarray = array_slice($arguments, array_find_key($arguments, fn($item) => $item === '--data') + 1);

    $processed = [];

    foreach($subarray as $k=>$value) {
        if (str_contains($value,"|")) {
            $processed[$k] = explode('|', $value);
        }
        else {
            $processed[$k] = $value;
        }
    }

    $processed[] = $printer;
    $printer->printLine(PHP_EOL);


    if ($cache->set($name, $age, ...$processed)) {
        $printer->printLine("Cache context saved successfully.", GREEN);
    }
    else {
        $printer->printLine("Cache context saving failed", RED);
    }

    $printer->printLine(PHP_EOL);


}

function manualGetContext(\CLIPrinter $printer, ...$values) {

    $cache = cache();

    $arguments = $values[1] ?? [];

    $subarray = array_slice($arguments, array_find_key($arguments, fn($item) => $item === 'cache:get') + 1);

    $tag_names = [];
    $position = 0;

    foreach($subarray as $name_key) {
        if ($name_key !== '|' && $name_key !== ',') {
            $tag_names[$position][] = $name_key;
        }
        else {
            $position += 1;
        }
    }

    $tag_names = array_map(fn($items) => implode(" ", $items), $tag_names); 

    $data = $cache->getContexts($tag_names);

    $printer->printData($data);
    return 0;
}