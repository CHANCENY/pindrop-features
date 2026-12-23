<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\admin\src\Controller;

use RuntimeException;
use Simp\Pindrop\Message\Message;
use Simp\Pindrop\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class LogsController extends ControllerBase
{
    private const int PAGE_SIZE = 10;

    public function index(Request $request, string $route_name, array $options): Response
    {
        $loggerConfig = $this->getService('logger.config');
        $driver = strtolower((string) ($loggerConfig['driver'] ?? 'null'));

        if (!in_array($driver, ['file', 'database'], true)) {
            return new Response(
                'System log viewer is available only when LOG_DRIVER is set to file or database.',
                Response::HTTP_NOT_FOUND
            );
        }

        $requestedPage = filter_var(
            $request->query->all()['page'] ?? 1,
            FILTER_VALIDATE_INT
        );
        $requestedPage = $requestedPage === false ? 1 : max(1, $requestedPage);

        if ($driver === 'database') {
            $database = $this->getService('database');
            $total = $database->table('logs')->count();
            $pagination = $this->getPagination($total, $requestedPage);
            $logs = $database->table('logs')
                ->select([
                    'datetime',
                    'level',
                    'channel',
                    'message',
                    'context',
                    'exception_class',
                    'exception_message',
                ])
                ->orderBy('datetime', 'DESC')
                ->limit(self::PAGE_SIZE)
                ->offset(($pagination['page'] - 1) * self::PAGE_SIZE)
                ->get();
        } else {
            $fileLogs = $this->readFileLogs((string) $loggerConfig['file']);
            $total = count($fileLogs);
            $pagination = $this->getPagination($total, $requestedPage);
            $start = max(0, $total - ($pagination['page'] * self::PAGE_SIZE));
            $length = min(self::PAGE_SIZE, $total - (($pagination['page'] - 1) * self::PAGE_SIZE));
            $logs = array_reverse(array_slice($fileLogs, $start, $length));
        }

        $user = $this->getService('current_user')->getUser();

        return $this->renderTwig('templates/admin/logs.twig', [
            'logs' => $logs,
            'driver' => $driver,
            'pagination' => $pagination,
            'user' => $user,
            'can_clear_logs' => $user?->hasPermission('can_clear_system_logs') ?? false,
        ]);
    }

    public function clear(Request $request, string $route_name, array $options): Response
    {
        $loggerConfig = $this->getService('logger.config');
        $driver = strtolower((string) ($loggerConfig['driver'] ?? 'null'));

        if ($driver === 'database') {
            $this->getService('database')->table('logs')->delete();
        } elseif ($driver === 'file') {
            $this->getService('logger.file')->clearLog();
        } else {
            return new Response(
                'System log viewer is available only when LOG_DRIVER is set to file or database.',
                Response::HTTP_NOT_FOUND
            );
        }

        Message::info('System logs have been cleared.');

        return new RedirectResponse($request->getBaseUrl() . '/admin/logs');
    }

    private function getPagination(int $total, int $requestedPage): array
    {
        $totalPages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $requestedPage), $totalPages);

        return [
            'page' => $page,
            'total_pages' => $totalPages,
            'total' => $total,
        ];
    }

    private function readFileLogs(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }

        if (!is_readable($path)) {
            throw new RuntimeException('The configured log file is not readable.');
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new RuntimeException('Unable to read the configured log file.');
        }

        $logs = [];
        foreach ($lines as $line) {
            if (preg_match('/^\[([^\]]+)\]\s+([A-Z]+):\s+(.*)$/', $line, $matches)) {
                $logs[] = [
                    'datetime' => $matches[1],
                    'level' => $matches[2],
                    'channel' => null,
                    'message' => $matches[3],
                    'context' => null,
                    'exception_class' => null,
                    'exception_message' => null,
                ];
                continue;
            }

            $logs[] = [
                'datetime' => null,
                'level' => null,
                'channel' => null,
                'message' => $line,
                'context' => null,
                'exception_class' => null,
                'exception_message' => null,
            ];
        }

        return $logs;
    }

}
