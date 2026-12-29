<?php
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: X-Requested-With');
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function readJsonState(string $path): ?array {
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function writeJsonState(string $path, array $data): void {
    $encoded = json_encode($data);
    if ($encoded !== false) {
        @file_put_contents($path, $encoded, LOCK_EX);
    }
}

function getNetworkStatistics(): array {
    $netDevContents = @file_get_contents('/proc/net/dev');
    if (!is_string($netDevContents) || $netDevContents === '') {
        return [];
    }

    $networkData = [];
    foreach (explode("\n", $netDevContents) as $line) {
        if (strpos($line, ':') === false) {
            continue;
        }
        $parts = preg_split('/\s+/', trim($line));
        if (!is_array($parts) || count($parts) < 10) {
            continue;
        }
        $interface = rtrim($parts[0], ':');
        if ($interface === '') {
            continue;
        }
        $networkData[$interface] = [
            'receivedBytes' => (float) $parts[1],
            'transmittedBytes' => (float) $parts[9],
        ];
    }

    return $networkData;
}

function detectNetworkInterface(array $networkStatistics): ?string {
    $requested = $_GET['iface'] ?? null;
    if (is_string($requested) && isset($networkStatistics[$requested])) {
        return $requested;
    }

    $routeContents = @file_get_contents('/proc/net/route');
    if (is_string($routeContents) && $routeContents !== '') {
        foreach (explode("\n", $routeContents) as $index => $line) {
            if ($index === 0 || trim($line) === '') {
                continue;
            }
            $cols = preg_split('/\s+/', trim($line));
            if (is_array($cols) && count($cols) >= 2 && $cols[1] === '00000000' && isset($networkStatistics[$cols[0]])) {
                return $cols[0];
            }
        }
    }

    if (isset($networkStatistics['eth0'])) {
        return 'eth0';
    }

    $fallback = null;
    foreach ($networkStatistics as $name => $counters) {
        if ($name === 'lo') {
            continue;
        }
        if ($fallback === null) {
            $fallback = $name;
        }
        if (($counters['receivedBytes'] + $counters['transmittedBytes']) > 0) {
            return $name;
        }
    }

    return $fallback;
}

function getCurrentNetworkSpeed(?string $interfaceName = null): array {
    $networkStatistics = getNetworkStatistics();
    $interfaceName = $interfaceName ?? detectNetworkInterface($networkStatistics);

    if ($interfaceName === null || !isset($networkStatistics[$interfaceName])) {
        return [
            'receivedSpeed' => 0.0,
            'transmittedSpeed' => 0.0,
        ];
    }

    $now = microtime(true);
    $currentStats = $networkStatistics[$interfaceName];
    $safeIface = preg_replace('/[^A-Za-z0-9_.-]/', '_', $interfaceName);
    $stateFile = sys_get_temp_dir() . '/aio_net_stats_' . $safeIface . '.json';
    $previousStats = readJsonState($stateFile);

    $receivedSpeed = 0.0;
    $transmittedSpeed = 0.0;

    if (
        is_array($previousStats)
        && isset($previousStats['receivedBytes'], $previousStats['transmittedBytes'], $previousStats['timestamp'])
    ) {
        $elapsed = $now - (float) $previousStats['timestamp'];
        $receivedDiff = $currentStats['receivedBytes'] - (float) $previousStats['receivedBytes'];
        $transmittedDiff = $currentStats['transmittedBytes'] - (float) $previousStats['transmittedBytes'];

        if ($elapsed > 0 && $receivedDiff >= 0 && $transmittedDiff >= 0) {
            $receivedSpeed = round($receivedDiff / $elapsed, 2);
            $transmittedSpeed = round($transmittedDiff / $elapsed, 2);
        }
    }

    writeJsonState($stateFile, [
        'receivedBytes' => $currentStats['receivedBytes'],
        'transmittedBytes' => $currentStats['transmittedBytes'],
        'timestamp' => $now,
    ]);

    return [
        'receivedSpeed' => $receivedSpeed,
        'transmittedSpeed' => $transmittedSpeed,
    ];
}

function getMemoryField(string $meminfo, string $field): string {
    if ($meminfo !== '' && preg_match('/^' . preg_quote($field, '/') . ':\s*(\d+)/m', $meminfo, $matches)) {
        return $matches[1];
    }
    return '0';
}

function getCpuUtilization(): float {
    $statContents = @file_get_contents('/proc/stat');
    if (!is_string($statContents) || $statContents === '') {
        return 0.0;
    }

    $cpuLine = '';
    foreach (explode("\n", $statContents) as $line) {
        if (strpos($line, 'cpu ') === 0) {
            $cpuLine = $line;
            break;
        }
    }
    if ($cpuLine === '') {
        return 0.0;
    }

    $parts = preg_split('/\s+/', trim($cpuLine));
    if (!is_array($parts) || count($parts) < 5) {
        return 0.0;
    }

    $cpuData = array_map('intval', array_slice($parts, 1));
    $stateFile = sys_get_temp_dir() . '/aio_cpu_stats.json';
    $previousCpuData = readJsonState($stateFile);

    $cpuUtilization = 0.0;
    if (is_array($previousCpuData) && count($previousCpuData) === count($cpuData)) {
        $cpuTimeDiff = array_map(
            static function (int $current, $previous): int {
                return $current - (int) $previous;
            },
            $cpuData,
            $previousCpuData
        );
        $totalCpuTimeDiff = array_sum($cpuTimeDiff);
        $idleCpuTimeDiff = max(0, $cpuTimeDiff[3] + ($cpuTimeDiff[4] ?? 0));
        if ($totalCpuTimeDiff > 0) {
            $cpuUtilization = (1.0 - ($idleCpuTimeDiff / $totalCpuTimeDiff)) * 100.0;
        }
    } else {
        $totalCpuTime = array_sum($cpuData);
        $idleCpuTime = $cpuData[3] + ($cpuData[4] ?? 0);
        if ($totalCpuTime > 0) {
            $cpuUtilization = (1.0 - ($idleCpuTime / $totalCpuTime)) * 100.0;
        }
    }

    writeJsonState($stateFile, $cpuData);
    return round(max(0.0, min(100.0, $cpuUtilization)), 2);
}

function scanTemperaturePaths(array $paths, string $labelFilename, array $preferredLabels): ?float {
    $bestPreferred = null;
    $bestFallback = null;

    foreach ($paths as $tempPath) {
        $rawTemp = @file_get_contents($tempPath);
        if (!is_string($rawTemp) || !is_numeric(trim($rawTemp))) {
            continue;
        }
        $milliDeg = (float) trim($rawTemp);
        if ($milliDeg <= 0 || $milliDeg >= 200000) {
            continue;
        }
        $labelPath = dirname($tempPath) . '/' . $labelFilename;
        $label = is_file($labelPath) ? trim((string) @file_get_contents($labelPath)) : '';
        if (in_array($label, $preferredLabels, true)) {
            $bestPreferred = $bestPreferred === null ? $milliDeg : max($bestPreferred, $milliDeg);
        } else {
            $bestFallback = $bestFallback === null ? $milliDeg : max($bestFallback, $milliDeg);
        }
    }

    $chosen = $bestPreferred ?? $bestFallback;
    return $chosen !== null ? round($chosen / 1000.0, 2) : null;
}

function getSystemTemperature(): ?float {
    $thermal = scanTemperaturePaths(
        glob('/sys/class/thermal/thermal_zone*/temp') ?: [],
        'type',
        ['x86_pkg_temp', 'cpu-thermal', 'soc_thermal', 'soc-thermal', 'acpitz']
    );
    if ($thermal !== null) {
        return $thermal;
    }

    return scanTemperaturePaths(
        glob('/sys/class/hwmon/hwmon*/temp*_input') ?: [],
        'name',
        ['coretemp', 'k10temp', 'zenpower', 'cpu_thermal', 'acpitz']
    );
}

function getBootTimestamp(): ?int {
    $uptimeContents = @file_get_contents('/proc/uptime');
    if (is_string($uptimeContents) && $uptimeContents !== '') {
        $parts = preg_split('/\s+/', trim($uptimeContents));
        if (is_array($parts) && isset($parts[0]) && is_numeric($parts[0])) {
            return (int) round(microtime(true) - (float) $parts[0]);
        }
    }

    if (function_exists('exec')) {
        $bootStr = trim((string) @exec('uptime -s'));
        if ($bootStr !== '') {
            $ts = strtotime($bootStr);
            if ($ts !== false) {
                return $ts;
            }
        }
    }

    return null;
}

$networkSpeeds = getCurrentNetworkSpeed();
$meminfo = @file_get_contents('/proc/meminfo');
$meminfo = is_string($meminfo) ? $meminfo : '';

$stats = [
    'netspd' => [
        'in' => $networkSpeeds['receivedSpeed'],
        'out' => $networkSpeeds['transmittedSpeed'],
    ],
    'time' => microtime(true),
    'temp' => getSystemTemperature(),
    'util' => getCpuUtilization(),
    'memo' => [
        'total' => getMemoryField($meminfo, 'MemTotal'),
        'avail' => getMemoryField($meminfo, 'MemAvailable'),
    ],
    'uptime' => getBootTimestamp(),
];

echo json_encode($stats);
