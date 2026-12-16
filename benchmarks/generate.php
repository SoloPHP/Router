<?php

declare(strict_types=1);

/*
 * URL generation speed for named routes in a prebuilt table: microseconds per URL, median of
 * several runs. The workload mirrors lookup.php: each request is generated back from its route
 * name and parameters, and every library must return the same path.
 *
 * php generate.php [--libraries=solo,leaf,symfony,slim] [--layouts=...] [--counts=100,1000]
 *                  [--profiles=static,dynamic,mixed] [--runs=7] [--urls=10000] [--json=file]
 */

require __DIR__ . '/bootstrap.php';

$options = getopt('', ['libraries:', 'layouts:', 'counts:', 'profiles:', 'runs:', 'urls:', 'json:']);
$libraries = listOption($options, 'libraries', LIBRARIES);
$runs = (int) ($options['runs'] ?? 7);
$urls = (int) ($options['urls'] ?? 10_000);

$results = [];
foreach (listOption($options, 'layouts', LAYOUTS) as $layout) {
    foreach (array_map('intval', listOption($options, 'counts', ['100', '1000'])) as $count) {
        $routes = routes($layout, $count);
        $measured = array_values(array_filter(
            $libraries,
            static fn(string $library): bool => supportsGeneration($library, $layout)
        ));
        $generators = [];
        foreach ($measured as $library) {
            $generators[$library] = generator($library, $routes);
        }

        foreach (listOption($options, 'profiles', GENERATION_PROFILES) as $profile) {
            // The name and parameters of each request, and the path every library must return
            $calls = array_map(
                static fn(array $request): array => [$request[2][0], $request[2][1], $request[1]],
                requests($layout, $count, $profile, $urls)
            );

            // Checks every result and warms every route before timing.
            foreach ($measured as $library) {
                foreach ($calls as [$name, $params, $expected]) {
                    $actual = $generators[$library]($name, $params);
                    if ($actual !== $expected) {
                        throw new RuntimeException(sprintf(
                            '%s generated %s for %s %s, expected %s',
                            $library,
                            $actual,
                            $name,
                            json_encode($params),
                            $expected
                        ));
                    }
                }
            }

            $samples = array_fill_keys($measured, []);
            for ($run = 0; $run < $runs; $run++) {
                // Rotate the order to avoid a systematic first or last position.
                $shift = $run % count($measured);
                foreach ([...array_slice($measured, $shift), ...array_slice($measured, 0, $shift)] as $library) {
                    $generate = $generators[$library];
                    $start = hrtime(true);
                    foreach ($calls as [$name, $params]) {
                        $generate($name, $params);
                    }
                    $samples[$library][] = (hrtime(true) - $start) / 1000 / $urls;
                }
            }

            $row = ['layout' => $layout, 'routes' => $count, 'profile' => $profile];
            foreach ($libraries as $library) {
                $row[$library] = isset($samples[$library]) ? round(median($samples[$library]), 3) : null;
            }
            $results[] = $row;
            fwrite(STDERR, '.');
        }
    }
}
fwrite(STDERR, PHP_EOL);

printf("| Layout | Routes | Profile | %s |\n", implode(' | ', $libraries));
printf("|---|---:|---|%s\n", str_repeat('---:|', count($libraries)));
foreach ($results as $row) {
    $cells = array_map(static fn(string $l) => $row[$l] === null ? '—' : number_format($row[$l], 2), $libraries);
    printf("| %s | %d | %s | %s |\n", $row['layout'], $row['routes'], $row['profile'], implode(' | ', $cells));
}

if (isset($options['json'])) {
    $report = [
        'recorded_at_utc' => gmdate('c'),
        'unit' => 'microseconds per generated URL, median',
        'runs' => $runs,
        'urls_per_run' => $urls,
        'solo_source' => realpath($soloSource),
        'environment' => environment(),
        'results' => $results,
    ];
    file_put_contents($options['json'], json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
}
