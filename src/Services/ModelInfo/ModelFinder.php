<?php

namespace Padmission\DataLens\Services\ModelInfo;

use Composer\Autoload\ClassLoader;
use Error;
use Exception;
use FilesystemIterator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

class ModelFinder
{
    private static ?ClassLoader $composerLoader = null;

    private static array $normalizedClassMap = [];

    private static bool $classMapNormalized = false;

    public static function all(
        ?string $directory = null,
        ?string $basePath = null,
        ?string $baseNamespace = null,
    ): Collection {
        $directory ??= app_path();
        $basePath ??= base_path();
        $baseNamespace ??= '';

        return collect(static::getFilesRecursively($directory))
            ->map(fn (string $path): SplFileInfo => new SplFileInfo($path))
            ->map(fn (SplFileInfo $file): ?string => self::getClassNameFromFile($file, $basePath, $baseNamespace))
            ->filter()
            ->map(function (string $class): ?ReflectionClass {
                try {
                    return new ReflectionClass($class);
                } catch (Exception | Error) {
                    return null;
                }
            })
            ->filter()
            ->filter(fn (ReflectionClass $class): bool => $class->isSubclassOf(Model::class))
            ->filter(fn (ReflectionClass $class): bool => ! $class->isAbstract())
            ->map(fn (ReflectionClass $reflectionClass): string => $reflectionClass->getName())
            ->values();
    }

    protected static function getClassNameFromFile(
        SplFileInfo $file,
        string $basePath,
        string $baseNamespace
    ): ?string {
        $filePath = $file->getRealPath();
        if ($filePath === false) {
            return null;
        }

        $loader = self::getComposerLoader();
        if ($loader instanceof ClassLoader) {
            $className = self::resolveClassNameFromComposer($loader, $filePath);
            if ($className !== null) {
                return $className;
            }
        }

        $relativePath = str_replace([$basePath . DIRECTORY_SEPARATOR, $basePath], '', $filePath);
        $relativePath = str_replace('.php', '', $relativePath);

        $className = str_replace([DIRECTORY_SEPARATOR, '/'], '\\', $relativePath);

        if (str_starts_with($className, 'app\\')) {
            $className = app()->getNamespace() . substr($className, 4);
        } elseif ($baseNamespace !== '' && $baseNamespace !== '0') {
            $className = rtrim($baseNamespace, '\\') . '\\' . $className;
        }

        $parts = explode('\\', $className);

        return implode('\\', $parts);
    }

    protected static function resolveClassNameFromComposer(ClassLoader $loader, string $filePath): ?string
    {
        $normalizedPath = str_replace('\\', '/', $filePath);

        foreach ($loader->getPrefixesPsr4() as $namespace => $paths) {
            foreach ($paths as $path) {
                $realPath = realpath($path);
                if ($realPath === false) {
                    continue;
                }
                $normalizedBasePath = rtrim(str_replace('\\', '/', $realPath), '/') . '/';
                if (str_starts_with($normalizedPath, $normalizedBasePath)) {
                    $relativePath = substr($normalizedPath, strlen($normalizedBasePath));
                    $className = str_replace('/', '\\', substr($relativePath, 0, -4));

                    return rtrim($namespace, '\\') . '\\' . $className;
                }
            }
        }

        foreach ($loader->getPrefixes() as $paths) {
            foreach ($paths as $path) {
                $realPath = realpath($path);
                if ($realPath === false) {
                    continue;
                }
                $normalizedBasePath = rtrim(str_replace('\\', '/', $realPath), '/') . '/';
                if (str_starts_with($normalizedPath, $normalizedBasePath)) {
                    $relativePath = substr($normalizedPath, strlen($normalizedBasePath));

                    return str_replace('/', '\\', substr($relativePath, 0, -4));
                }
            }
        }

        $classMap = self::getNormalizedClassMap($loader);

        return $classMap[$filePath] ?? null;
    }

    protected static function getComposerLoader(): ?ClassLoader
    {
        if (! self::$composerLoader instanceof ClassLoader) {
            $autoloadFile = base_path('vendor/autoload.php');
            if (! file_exists($autoloadFile)) {
                return null;
            }

            $loader = require $autoloadFile;
            self::$composerLoader = $loader instanceof ClassLoader ? $loader : null;
        }

        return self::$composerLoader;
    }

    protected static function getNormalizedClassMap(ClassLoader $loader): array
    {
        if (! self::$classMapNormalized) {
            $classMap = $loader->getClassMap();
            self::$normalizedClassMap = [];

            foreach ($classMap as $class => $path) {
                $realPath = realpath($path);
                if ($realPath !== false) {
                    self::$normalizedClassMap[$realPath] = $class;
                }
            }

            self::$classMapNormalized = true;
        }

        return self::$normalizedClassMap;
    }

    protected static function getFilesRecursively(string $path): array
    {
        if (! is_dir($path)) {
            return [];
        }

        $files = [];

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        } catch (Exception $e) {
            report($e);
        }

        return $files;
    }
}
