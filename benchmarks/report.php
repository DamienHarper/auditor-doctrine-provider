<?php

declare(strict_types=1);

/*
 * Compares two PHPBench runs dumped with --dump-file, as a Markdown table.
 *
 *   php benchmarks/report.php base.xml head.xml [--threshold=15] [--title="…"]
 *
 * Per subject: the median time of its iterations in each run, the difference, and the noise (the larger relative
 * standard deviation of the two runs). A subject is flagged when it is slower by more than the threshold and by more
 * than the noise. The subjects *WithoutAuditor do not run the code of the package: their difference is the noise
 * of the machine between the two runs, they are never flagged. The exit code is always 0: the report informs, it does
 * not block.
 */

/**
 * @return array<string, list<float>> times of the iterations (microseconds), by "Class::subject (set)"
 */
function readDump(string $path): array
{
    $xml = @simplexml_load_file($path);
    if (false === $xml) {
        fwrite(STDERR, "Cannot read the PHPBench dump {$path}.\n");

        exit(1);
    }

    $times = [];
    foreach ($xml->xpath('//benchmark') ?: [] as $benchmark) {
        $class = (string) $benchmark['class'];
        $class = substr($class, (int) strrpos($class, '\\') + 1);
        foreach ($benchmark->subject as $subject) {
            foreach ($subject->variant as $variant) {
                $set = (string) ($variant->{'parameter-set'}['name'] ?? '');
                $key = $class.'::'.$subject['name'].('' !== $set ? ' ('.$set.')' : '');
                foreach ($variant->iteration as $iteration) {
                    $times[$key][] = (float) $iteration['time-avg'];
                }
            }
        }
    }

    return $times;
}

/**
 * @param list<float> $values
 */
function median(array $values): float
{
    sort($values);
    $count = count($values);
    $middle = intdiv($count, 2);

    return 0 === $count % 2 ? ($values[$middle - 1] + $values[$middle]) / 2 : $values[$middle];
}

/**
 * @param list<float> $values
 */
function rstdev(array $values): float
{
    $count = count($values);
    if ($count < 2) {
        return 0.0;
    }

    $mean = array_sum($values) / $count;
    if (0.0 === $mean) {
        return 0.0;
    }

    $variance = array_sum(array_map(static fn (float $value): float => ($value - $mean) ** 2, $values)) / ($count - 1);

    return 100 * sqrt($variance) / $mean;
}

function duration(float $microseconds): string
{
    return match (true) {
        $microseconds >= 1_000_000 => sprintf('%.2f s', $microseconds / 1_000_000),
        $microseconds >= 1_000 => sprintf('%.2f ms', $microseconds / 1_000),
        default => sprintf('%.0f µs', $microseconds),
    };
}

// getopt() stops at the first file name: the options are read by hand, before or after the files
$arguments = [];
$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (1 === preg_match('/^--(threshold|title)=(.*)$/s', $argument, $match)) {
        $options[$match[1]] = $match[2];
    } elseif (!str_starts_with($argument, '--')) {
        $arguments[] = $argument;
    } else {
        fwrite(STDERR, "Unknown option {$argument}.\n");

        exit(1);
    }
}

if (2 !== count($arguments)) {
    fwrite(STDERR, "Usage: php benchmarks/report.php base.xml head.xml [--threshold=15] [--title=…]\n");

    exit(1);
}

$threshold = (float) ($options['threshold'] ?? 15);
$base = readDump($arguments[0]);
$head = readDump($arguments[1]);

$rows = [];
$flagged = 0;
foreach ($head as $key => $times) {
    $after = median($times);
    if (!isset($base[$key])) {
        $rows[] = sprintf('| %s | — | %s | new | ±%.1f %% | |', $key, duration($after), rstdev($times));

        continue;
    }

    $before = median($base[$key]);
    $diff = 0.0 === $before ? 0.0 : 100 * ($after - $before) / $before;
    $noise = max(rstdev($base[$key]), rstdev($times));
    $reference = str_ends_with($key, 'WithoutAuditor') || str_contains($key, 'WithoutAuditor ');
    $slower = !$reference && $diff > $threshold && $diff > $noise;
    $flagged += (int) $slower;
    $verdict = match (true) {
        $reference => 'noise reference',
        $slower => '⚠️ slower',
        $diff < -$threshold && -$diff > $noise => 'faster',
        default => '',
    };
    $rows[] = sprintf('| %s | %s | %s | %+.1f %% | ±%.1f %% | %s |', $key, duration($before), duration($after), $diff, $noise, $verdict);
}

// a subject renamed, or whose run failed on this side, is not silently lost
foreach (array_diff_key($base, $head) as $key => $times) {
    $rows[] = sprintf('| %s | %s | — | removed | ±%.1f %% | |', $key, duration(median($times)), rstdev($times));
}

$title = $options['title'] ?? 'Benchmarks';
echo '### ', $title, ': ', 0 === $flagged
    ? sprintf('no subject slower by more than %s %%', $threshold)
    : sprintf('⚠️ %d subject(s) slower by more than %s %%', $flagged, $threshold), "\n\n";
echo "| Subject | Base | This run | Diff | Noise | |\n|---|---:|---:|---:|---:|---|\n";
echo implode("\n", $rows), "\n";
