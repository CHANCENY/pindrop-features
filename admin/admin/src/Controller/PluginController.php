<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\admin\src\Controller;

use Psr\Container\ContainerInterface;
use Simp\Pindrop\Controller\ControllerBase;
use Simp\Pindrop\Modules\admin\src\Services\AdminService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/**
 * Plugin Controller
 * 
 * Handles plugin management routes and operations.
 */
class PluginController extends ControllerBase
{
    private const string GITHUB_PLUGIN_REPOSITORY = 'CHANCENY/pindrop-features';
    private const string GITHUB_PLUGIN_BRANCHES_API = 'https://api.github.com/repos/CHANCENY/pindrop-features/branches?per_page=100';
    private const int GITHUB_PLUGIN_CATALOG_TTL = 3600;

    public function __construct(private readonly AdminService $adminService)
    {
        parent::__construct();
    }

    public static function create(ContainerInterface $container): static
    {
        return new self($container->get('admin.service'));
    }

    /**
     * List all plugins
     */
    public function index(Request $request, string $route_name, array $options): Response
    {
        return $this->renderTwig('admin/plugins.twig', [
            'page_title' => 'Plugins',
            'plugins' => $this->adminService->getPlugins()
        ]);
    }
    
    /**
     * Install a plugin
     */
    public function install(Request $request, string $route_name, array $options): Response
    {
        if ($request->isMethod('POST')) {
            $pluginName = $request->query->get('plugin');

            if (!is_string($pluginName) || $pluginName === '') {
                return $this->json([
                    'success' => false,
                    'message' => 'Plugin name required'
                ], 400);
            }

            try {
                $source = $request->query->get('source', 'local');
                if (!in_array($source, ['local', 'github'], true)) {
                    return $this->json([
                        'success' => false,
                        'message' => 'Invalid plugin source.'
                    ], 400);
                }

                $result = $source === 'github'
                    ? $this->installGithubPlugin($pluginName)
                    : $this->adminService->installPlugin($pluginName);

                return $this->json($result, $result['success'] ? 200 : 400);
            } catch (\RuntimeException $e) {
                return $this->json([
                    'success' => false,
                    'message' => $e->getMessage()
                ], 400);
            } catch (\Exception $e) {
                return $this->json([
                    'success' => false,
                    'message' => 'Plugin installation failed: ' . $e->getMessage()
                ], 500);
            }
        }

        $catalog = $this->getGithubPluginCatalog();
        $knownPluginIds = array_fill_keys(array_keys($this->adminService->getPlugins()), true);
        $githubPlugins = array_values(array_filter(
            $catalog['plugins'],
            static fn(array $plugin): bool => !isset($knownPluginIds[$plugin['id']])
        ));

        return $this->renderTwig('admin/plugins/install.twig', [
            'page_title' => 'Install Plugin',
            'available_plugins' => $this->getAvailablePlugins(),
            'github_plugins' => $githubPlugins,
            'github_catalog_error' => $catalog['error']
        ]);
    }
    
    /**
     * Get available plugins for installation
     */
    private function getAvailablePlugins(): array
    {
        $allPlugins = $this->adminService->getPlugins();
        $availablePlugins = [];
        
        foreach ($allPlugins as $plugin) {
            // Only show plugins that are not installed
            if (!($plugin['installed'] ?? false)) {
                $availablePlugins[] = $plugin;
            }
        }
        
        return $availablePlugins;
    }

    /**
     * Load plugin branches from the public feature repository, using a local
     * cache to avoid repeatedly consuming GitHub's unauthenticated API quota.
     *
     * @return array{plugins: array, error: ?string}
     */
    private function getGithubPluginCatalog(): array
    {
        $cacheFile = $this->getGithubPluginCatalogCacheFile();
        $cachedPlugins = [];
        $cachedAt = 0;

        if (is_file($cacheFile)) {
            $cachedJson = file_get_contents($cacheFile);
            if ($cachedJson !== false) {
                try {
                    $cachedCatalog = json_decode($cachedJson, true, flags: JSON_THROW_ON_ERROR);
                    if (isset($cachedCatalog['fetched_at'], $cachedCatalog['plugins'])
                        && is_int($cachedCatalog['fetched_at'])
                        && is_array($cachedCatalog['plugins'])) {
                        $cachedAt = $cachedCatalog['fetched_at'];
                        $cachedPlugins = array_values(array_filter(
                            $cachedCatalog['plugins'],
                            static fn(mixed $plugin): bool => is_array($plugin)
                                && isset($plugin['id'], $plugin['branch'], $plugin['name'], $plugin['branch_url'])
                                && is_string($plugin['id'])
                                && is_string($plugin['branch'])
                                && is_string($plugin['name'])
                                && is_string($plugin['branch_url'])
                                && $plugin['id'] === $plugin['branch']
                                && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/D', $plugin['id']) === 1
                        ));

                        if ($cachedAt > time() - self::GITHUB_PLUGIN_CATALOG_TTL) {
                            return ['plugins' => $cachedPlugins, 'error' => null];
                        }
                    }
                } catch (\JsonException $e) {
                    error_log('[Pindrop] Ignoring invalid GitHub plugin catalog cache: ' . $e->getMessage());
                }
            }
        }

        try {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => "Accept: application/vnd.github+json\r\nUser-Agent: Pindrop-Plugin-Manager\r\n",
                    'timeout' => 8,
                    'ignore_errors' => true,
                ],
            ]);
            $response = @file_get_contents(self::GITHUB_PLUGIN_BRANCHES_API, false, $context);

            if ($response === false) {
                throw new \RuntimeException('GitHub plugin catalog could not be reached.');
            }

            $statusLine = $http_response_header[0] ?? '';
            if (!preg_match('/\s200(?:\s|$)/', $statusLine)) {
                throw new \RuntimeException('GitHub plugin catalog returned an unexpected response.');
            }

            $branches = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($branches) || !array_is_list($branches)) {
                throw new \RuntimeException('GitHub plugin catalog response is invalid.');
            }

            $plugins = [];
            foreach ($branches as $branch) {
                if (!is_array($branch)) {
                    continue;
                }

                $branchName = $branch['name'] ?? '';
                if (!is_string($branchName) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/D', $branchName)) {
                    continue;
                }

                $displayName = ucwords(str_replace(['_', '-'], ' ', $branchName));
                $plugins[] = [
                    'id' => $branchName,
                    'name' => $displayName,
                    'branch' => $branchName,
                    'branch_url' => 'https://github.com/' . self::GITHUB_PLUGIN_REPOSITORY
                        . '/tree/' . rawurlencode($branchName) . '/' . rawurlencode($branchName),
                ];
            }

            $this->writeGithubPluginCatalogCache($cacheFile, $plugins);

            return ['plugins' => $plugins, 'error' => null];
        } catch (\RuntimeException | \JsonException $e) {
            error_log('[Pindrop] Failed to load GitHub plugin catalog: ' . $e->getMessage());

            if ($cachedPlugins !== []) {
                return [
                    'plugins' => $cachedPlugins,
                    'error' => 'GitHub could not be reached; showing the last cached plugin list.'
                ];
            }

            return [
                'plugins' => [],
                'error' => 'GitHub plugin listings are currently unavailable.'
            ];
        }
    }

    private function getGithubPluginCatalogCacheFile(): string
    {
        $cacheRoot = rtrim(
            getenv('CACHE_DIR') ?: dirname(__DIR__, 5) . '/var/cache',
            DIRECTORY_SEPARATOR
        );

        return $cacheRoot . '/plugins/github-feature-branches.json';
    }

    private function writeGithubPluginCatalogCache(string $cacheFile, array $plugins): void
    {
        $cacheDirectory = dirname($cacheFile);
        if (!is_dir($cacheDirectory) && !mkdir($cacheDirectory, 0755, true) && !is_dir($cacheDirectory)) {
            error_log('[Pindrop] Could not create GitHub plugin catalog cache directory.');
            return;
        }

        $temporaryFile = $cacheFile . '.' . getmypid() . '.tmp';
        $json = json_encode(
            ['fetched_at' => time(), 'plugins' => $plugins],
            JSON_THROW_ON_ERROR
        );

        if (file_put_contents($temporaryFile, $json, LOCK_EX) === false
            || !rename($temporaryFile, $cacheFile)) {
            if (is_file($temporaryFile)) {
                unlink($temporaryFile);
            }
            error_log('[Pindrop] Could not write GitHub plugin catalog cache.');
        }
    }

    /**
     * Download and install a plugin branch from the feature repository.
     */
    private function installGithubPlugin(string $pluginId): array
    {
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/D', $pluginId)) {
            throw new \RuntimeException('Invalid plugin identifier.');
        }

        $catalog = $this->getGithubPluginCatalog();
        $branch = null;
        foreach ($catalog['plugins'] as $plugin) {
            if ($plugin['id'] === $pluginId && $plugin['branch'] === $pluginId) {
                $branch = $plugin['branch'];
                break;
            }
        }

        if ($branch === null) {
            throw new \RuntimeException(
                $catalog['error'] ?? 'Plugin branch not found in the GitHub catalog.'
            );
        }

        $pluginManager = $this->adminService->getPluginManager();
        if ($pluginManager->getPlugin($pluginId) !== null) {
            throw new \RuntimeException("Plugin '{$pluginId}' already exists locally.");
        }

        $contribDirectory = rtrim($pluginManager->getPluginRoot(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'contrib';
        if (!is_dir($contribDirectory)
            && !mkdir($contribDirectory, 0755, true)
            && !is_dir($contribDirectory)) {
            throw new \RuntimeException('Could not create the contributed plugins directory.');
        }

        $targetDirectory = $contribDirectory . DIRECTORY_SEPARATOR . $pluginId;
        if (file_exists($targetDirectory)) {
            throw new \RuntimeException("Plugin directory '{$pluginId}' already exists.");
        }

        $temporaryDirectory = $contribDirectory . DIRECTORY_SEPARATOR
            . '.github-install-' . bin2hex(random_bytes(8));
        if (!mkdir($temporaryDirectory, 0755)) {
            throw new \RuntimeException('Could not create a temporary plugin download directory.');
        }

        try {
            $repositoryDirectory = $temporaryDirectory . DIRECTORY_SEPARATOR . 'repository';
            $process = proc_open(
                [
                    'git',
                    'clone',
                    '--quiet',
                    '--depth=1',
                    '--branch',
                    $branch,
                    '--single-branch',
                    'https://github.com/' . self::GITHUB_PLUGIN_REPOSITORY . '.git',
                    $repositoryDirectory,
                ],
                [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['redirect', 1],
                ],
                $pipes
            );

            if (!is_resource($process)) {
                throw new \RuntimeException('Could not start Git to download the plugin.');
            }

            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $exitCode = proc_close($process);

            if ($exitCode !== 0) {
                throw new \RuntimeException('GitHub plugin download failed: ' . trim($output));
            }

            $sourceDirectory = $repositoryDirectory . DIRECTORY_SEPARATOR . $pluginId;
            if (!is_dir($sourceDirectory)) {
                throw new \RuntimeException('The selected branch does not contain its matching plugin folder.');
            }

            $pluginInfo = $this->validatePluginStructure($sourceDirectory);
            if ($pluginInfo === null) {
                throw new \RuntimeException('The selected branch does not contain a valid plugin info.yml.');
            }

            if (file_exists($targetDirectory) || !rename($sourceDirectory, $targetDirectory)) {
                throw new \RuntimeException('Could not move the downloaded plugin into modules/contrib.');
            }

            $newPlugins = $pluginManager->rediscoverPlugins();
            if (!in_array($pluginId, $newPlugins, true) || !$pluginManager->installPlugin($pluginId)) {
                throw new \RuntimeException(
                    "Plugin files were downloaded, but '{$pluginId}' could not be installed. "
                    . 'The plugin remains in modules/contrib for review.'
                );
            }

            return [
                'success' => true,
                'message' => "Plugin '{$pluginId}' downloaded and installed successfully.",
                'plugin' => $pluginInfo,
            ];
        } finally {
            $this->removeTemporaryDirectory($temporaryDirectory);
        }
    }

    private function removeTemporaryDirectory(string $directory): void
    {
        if (is_link($directory) || is_file($directory)) {
            unlink($directory);
            return;
        }

        if (!is_dir($directory)) {
            return;
        }

        foreach (array_diff(scandir($directory), ['.', '..']) as $entry) {
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_link($path) || is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                $this->removeTemporaryDirectory($path);
            }
        }

        rmdir($directory);
    }
    
    /**
     * Uninstall a plugin
     */
    public function uninstall(Request $request, string $route_name,array $options): Response
    {
        $plugin = $request->query->get('plugin');
        if (!$plugin) {
            return $this->json([
                'success' => false,
                'message' => 'Plugin name required'
            ], 400);
        }
        
        $result = $this->adminService->uninstallPlugin($plugin);
        
        return $this->json([
            'success' => $result['success'],
            'message' => $result['message']
        ], $result['success'] ? 200 : 400);
    }
    
    /**
     * Enable a plugin
     */
    public function enable(Request $request, string $route_name,array $options): Response
    {
        $plugin = $request->query->get('plugin');
        if (!$plugin) {
            return $this->json([
                'success' => false,
                'message' => 'Plugin name required'
            ], 400);
        }
        
        $result = $this->adminService->enablePlugin($plugin);
        
        return $this->json([
            'success' => $result['success'],
            'message' => $result['message']
        ], $result['success'] ? 200 : 400);
    }
    
    /**
     * Disable a plugin
     */
    public function disable(Request $request, string $route_name,array $options): Response
    {
        $plugin = $request->query->get('plugin');
        if (!$plugin) {
            return $this->json([
                'success' => false,
                'message' => 'Plugin name required'
            ], 400);
        }
        
        $result = $this->adminService->disablePlugin($plugin);
        
        return $this->json([
            'success' => $result['success'],
            'message' => $result['message']
        ], $result['success'] ? 200 : 400);
    }
    
    /**
     * Configure a plugin
     */
    public function config(Request $request, string $route_name,array $options): Response
    {
        $plugin = $request->query->get('plugin');
        if (!$plugin) {
            return $this->json([
                'success' => false,
                'message' => 'Plugin name required'
            ], 400);
        }
        
        if ($request->isMethod('POST')) {
            $config = $request->get('config', []);
            $result = $this->savePluginConfig($plugin, $config);
            
            if ($result['success']) {
                return $this->json([
                    'success' => true,
                    'message' => 'Plugin configuration saved'
                ]);
            } else {
                return $this->json([
                    'success' => false,
                    'message' => $result['message']
                ], 400);
            }
        }
        
        return $this->renderTwig('admin/plugins/config.twig', [
            'page_title' => 'Configure Plugin',
            'plugin' => $plugin,
            'config' => $this->getPluginConfig($plugin)
        ]);
    }
    
    /**
     * Get plugin configuration
     */
    private function getPluginConfig(string $pluginName): array
    {
        return $this->adminService->getPlugin($pluginName)['configuration'] ?? [];
    }
    
    /**
     * Save plugin configuration
     */
    private function savePluginConfig(string $pluginName, array $config): array
    {
        // Placeholder - would save actual plugin configuration
        return [
            'success' => true,
            'message' => 'Configuration saved successfully'
        ];
    }
    
    /**
     * Scan for new plugins
     */
    public function scan(Request $request, string $route_name,array $options): Response
    {
        try {
            // Use PluginManager to re-discover plugins
            $newPlugins = $this->adminService->getPluginManager()->rediscoverPlugins();
            
            $installedPlugins = [];
            $failedPlugins = [];
            
            // Install newly discovered plugins
            foreach ($newPlugins as $pluginId) {
                try {
                    $result = $this->adminService->getPluginManager()->installPlugin($pluginId);
                    if ($result) {
                        $installedPlugins[] = $pluginId;
                    } else {
                        $failedPlugins[] = $pluginId;
                    }
                } catch (\Exception) {
                    $failedPlugins[] = $pluginId;
                }
            }
            
            return $this->json([
                'success' => true,
                'message' => 'Scan completed successfully',
                'found' => count($newPlugins),
                'installed' => count($installedPlugins),
                'failed' => count($failedPlugins),
                'plugins' => $newPlugins,
                'installed_plugins' => $installedPlugins,
                'failed_plugins' => $failedPlugins
            ]);
            
        } catch (\Exception $e) {
            return $this->json([
                'success' => false,
                'message' => 'Scan failed: ' . $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * Upload and install a plugin
     */
    public function upload(Request $request, string $route_name,array $options): Response
    {
        try {
            if ($request->isMethod('POST')) {

                /**@var UploadedFile  $uploadedFile **/
                $uploadedFile = $request->files->get('plugin_file');
                
                if (!$uploadedFile) {
                    return $this->json([
                        'success' => false,
                        'message' => 'No file uploaded'
                    ], 400);
                }
                
                // Validate file type
                $allowedExtensions = ['zip', 'tar', 'gz'];
                $fileExtension = strtolower($uploadedFile->getClientOriginalExtension());
                
                if (!in_array($fileExtension, $allowedExtensions)) {
                    return $this->json([
                        'success' => false,
                        'message' => 'Invalid file type. Only ZIP, TAR, and GZ files are allowed.'
                    ], 400);
                }
                
                // Validate file size (max 10MB)
                $maxFileSize = 10 * 1024 * 1024; // 10MB
                if ($uploadedFile->getSize() > $maxFileSize) {
                    return $this->json([
                        'success' => false,
                        'message' => 'File too large. Maximum size is 10MB.'
                    ], 400);
                }
                
                // Create temporary directory for extraction
                $tempDir = "public://plugins/".uniqid();
                mkdir($tempDir, 0755, true);
                
                try {
                    // Move uploaded file to temp directory
                    $archivePath = "public://plugins/". $uploadedFile->getClientOriginalName();
                    $uploadedFile->move("public://plugins", $uploadedFile->getClientOriginalName());

                    // Extract archive
                    $pluginDir = $this->extractPluginArchive($archivePath, $tempDir);

                    if (!$pluginDir) {
                        throw new \Exception('Failed to extract plugin archive');
                    }
                    
                    // Validate plugin structure
                    $pluginInfo = $this->validatePluginStructure($pluginDir);
                    if (!$pluginInfo) {
                        throw new \Exception('Invalid plugin structure or missing info.yml');
                    }
                    
                    // Get plugin root directory
                    $pluginRoot = $this->adminService->getPluginManager()->getPluginRoot();
                    $list = explode('/', $pluginDir);
                    $name = end($list);
                    $contribRoot = $pluginRoot . '/contrib';
                    if (!is_dir($contribRoot)) {
                        mkdir($contribRoot, 0755, true);
                    }
                    $targetDir = $contribRoot . '/' . $name;
                    
                    // Check if plugin already exists
                    if (is_dir($targetDir)) {
                        throw new \Exception('Plugin already exists: ' . $name);
                    }
                    
                    // Move plugin to plugins directory
                    if (!rename($pluginDir, $targetDir)) {
                        throw new \Exception('Failed to move plugin to plugins directory');
                    }
                    
                    // Re-discover and install the plugin
                    $newPlugins = $this->adminService->getPluginManager()->rediscoverPlugins();
                    
                    if (in_array($name, $newPlugins)) {
                        $installed = $this->adminService->getPluginManager()->installPlugin($name);
                        if ($installed) {
                            return $this->json([
                                'success' => true,
                                'message' => 'Plugin uploaded and installed successfully: ' . $name,
                                'plugin' => $pluginInfo
                            ]);
                        }

                        return $this->json([
                            'success' => false,
                            'message' => 'Plugin uploaded but installation failed: ' . $name
                        ], 500);
                    } else {
                        return $this->json([
                            'success' => false,
                            'message' => 'Plugin uploaded but not recognized by system'
                        ], 500);
                    }
                    
                } finally {
                    // Clean up temporary directory
                    $this->removeDirectory($tempDir);
                }
            }
            
            return $this->json([
                'success' => false,
                'message' => 'Invalid request method'
            ], 405);
            
        } catch (\Exception $e) {
            return $this->json([
                'success' => false,
                'message' => 'Upload failed: ' . $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * Extract plugin archive
     */
    private function extractPluginArchive(string $archivePath, string $extractTo): ?string
    {
        $extension = strtolower(pathinfo($archivePath, PATHINFO_EXTENSION));
        /**@var FileSystemService  $fileSystem **/
        $fileSystem = getAppContainer()->get('filesystem');
        $archivePath = $fileSystem->getFileSystem()->resolvedRealPath($archivePath);
        $extractTo   = $fileSystem->getFileSystem()->resolvedRealPath($extractTo);

        try {
            if ($extension === 'zip') {
                $zip = new ZipArchive();
                if ($zip->open($archivePath) === TRUE) {
                    $zip->extractTo($extractTo);
                    $zip->close();

                    $list = array_diff(scandir($extractTo), ['..', '.']);
                    // Find the extracted plugin directory
                    foreach ($list as $item) {
                        $fullPath = $extractTo . DIRECTORY_SEPARATOR . $item;
                        if (is_dir($fullPath)) {
                            $info_file = $fullPath . DIRECTORY_SEPARATOR ."info.yml";

                            if (is_file($info_file)) {
                                return $fullPath;
                            }
                        }
                    }
                }
                else{
                    throw new \Exception('Invalid zip file');
                }
            } elseif (in_array($extension, ['tar', 'gz'])) {
                // Handle tar/gz archives
                $phar = new \PharData($archivePath);
                $phar->extractTo($extractTo);

                $list = array_diff(scandir($extractTo), ['..', '.']);
                // Find the extracted plugin directory
                foreach ($list as $item) {
                    $fullPath = $extractTo . DIRECTORY_SEPARATOR . $item;
                    if (is_dir($fullPath)) {
                        $info_file = $fullPath . DIRECTORY_SEPARATOR ."info.yml";

                        if (is_file($info_file)) {
                            return $fullPath;
                        }
                    }
                }
            }
        } catch (\Exception) {
            return null;
        }
        
        return null;
    }
    
    /**
     * Validate plugin structure and get info
     */
    private function validatePluginStructure(string $pluginDir): ?array
    {

        $infoFile = $pluginDir . '/info.yml';
        
        if (!file_exists($infoFile)) {
            return null;
        }

        try {
            $info = \Symfony\Component\Yaml\Yaml::parseFile($infoFile);
            
            // Validate required fields
            if (!isset($info['name']) || !isset($info['version'])) {
                return null;
            }
            
            return $info;
        } catch (\Exception) {

            return null;
        }
    }
    
    /**
     * Remove directory recursively
     */
    private function removeDirectory(string $dir): void
    {
        if (is_dir($dir)) {
            $files = array_diff(scandir($dir), ['.', '..']);
            foreach ($files as $file) {
                $path = $dir . '/' . $file;
                if (is_dir($path)) {
                    $this->removeDirectory($path);
                } else {
                    unlink($path);
                }
            }
            rmdir($dir);
        }
    }
}
