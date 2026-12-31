<?php

namespace Simp\Pindrop\Modules\xvideos\src\Controller;

use PDO;
use Simp\Pindrop\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class StatisticsController extends ControllerBase
{
    private const array TABLES = [
        'xvideos_videos',
        'xvideos_tags',
        'xvideos_performers',
        'xvideos_categories',
        'xvideos_channels',
        'xvideos_video_tags',
        'xvideos_video_performers',
        'xvideos_video_categories',
        'xvideos_video_channels',
    ];

    public function statistics(Request $request, string $route_name, array $options): Response
    {
        $database = \getAppContainer()->get('database');
        $connection = $database->getConnectionInfo();
        $databaseName = (string) ($connection['database'] ?? '');
        $meta = [];

        $placeholders = implode(', ', array_fill(0, count(self::TABLES), '?'));
        try {
            $statement = $database->queryRaw(
                'SELECT TABLE_NAME, ENGINE, TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH, DATA_FREE, '
                . 'AUTO_INCREMENT, TABLE_COLLATION, CREATE_TIME, UPDATE_TIME '
                . 'FROM information_schema.TABLES '
                . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (' . $placeholders . ')',
                $databaseName,
                ...self::TABLES
            );

            if ($statement !== false) {
                foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $meta[(string) $row['TABLE_NAME']] = $row;
                }
            }
        } catch (\Throwable) {
            $meta = [];
        }

        $tables = [];
        $totalRows = 0;
        $totalData = 0;
        $totalIndex = 0;

        foreach (self::TABLES as $table) {
            $info = $meta[$table] ?? [];
            $count = null;
            try {
                $count = $database->table($table)->count();
            } catch (\Throwable) {
                $count = null;
            }

            $dataLength = (int) ($info['DATA_LENGTH'] ?? 0);
            $indexLength = (int) ($info['INDEX_LENGTH'] ?? 0);
            $totalSize = $dataLength + $indexLength;

            if ($count !== null) {
                $totalRows += $count;
            }
            $totalData += $dataLength;
            $totalIndex += $indexLength;

            $tables[] = [
                'name' => $table,
                'count' => $count,
                'engine' => $info['ENGINE'] ?? '—',
                'estimated_rows' => $info['TABLE_ROWS'] ?? null,
                'data_length' => $dataLength,
                'data_size' => $this->formatBytes($dataLength),
                'index_length' => $indexLength,
                'index_size' => $this->formatBytes($indexLength),
                'total_size' => $this->formatBytes($totalSize),
                'data_free' => $this->formatBytes((int) ($info['DATA_FREE'] ?? 0)),
                'auto_increment' => $info['AUTO_INCREMENT'] ?? null,
                'collation' => $info['TABLE_COLLATION'] ?? '—',
                'create_time' => $info['CREATE_TIME'] ?? null,
                'update_time' => $info['UPDATE_TIME'] ?? null,
                'exists' => $info !== [],
            ];
        }

        return $this->renderTwig('@xvideos/statistics.html.twig', [
            'database_name' => $databaseName,
            'tables' => $tables,
            'total_rows' => $totalRows,
            'total_data_size' => $this->formatBytes($totalData),
            'total_index_size' => $this->formatBytes($totalIndex),
            'total_size' => $this->formatBytes($totalData + $totalIndex),
        ]);
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $unit = 0;

        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return $unit === 0
            ? sprintf('%d %s', (int) $value, $units[$unit])
            : sprintf('%.2f %s', $value, $units[$unit]);
    }
}
