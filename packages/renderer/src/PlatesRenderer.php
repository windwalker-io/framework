<?php

declare(strict_types=1);

namespace Windwalker\Renderer;

use Closure;
use League\Plates\Engine as Plates;

/**
 * The PlatesRenderer class.
 *
 * @since  2.0.9
 */
class PlatesRenderer extends AbstractEngineRenderer implements LayoutConverterInterface
{
    /**
     * Get default builder function.
     *
     * @return  Closure
     */
    public function getDefaultEngineBuilder(): Closure
    {
        return fn(array $options = []) => $this->createPlates(
            $options['base_dir'] ?? $options['paths'][0] ?? '',
            $options['file_extensions'][0] ?? 'phtml'
        );
    }

    protected function createPlates($directory = null, $fileExtension = 'php'): Plates
    {
        if (method_exists(Plates::class, 'create')) {
            return Plates::create($directory, $fileExtension);
        }

        return new Plates($directory, $fileExtension);
    }

    /**
     * @inheritDoc
     */
    public function make(string $layout, array $options = []): Closure
    {
        /** @var Plates $engine */
        $engine = $this->createEngine($options);

        return function (array $data) use ($engine, $layout, $options) {
            $extension = $engine->getFileExtension();
            [$name, $nameExtension] = $this->parseTemplateName($engine, $layout);

            $engine->setFileExtension($nameExtension);

            try {
                return $engine->render($name, $data, $options['attributes'] ?? []);
            } finally {
                $engine->setFileExtension($extension);
            }
        };
    }

    /**
     * Plates always appends its file extension to names, so if the layout is already a full file name,
     * we move the extension from name to engine. Templates can still refer to others without extension.
     *
     * @return  array{ string, ?string }  The template name and file extension.
     */
    protected function parseTemplateName(Plates $engine, string $layout): array
    {
        $extension = $engine->getFileExtension();
        $directory = (string) $engine->getDirectory();
        $name = $layout;

        // A relative directory may also be the leading part of a valid name, so try the name as is first.
        if (
            $directory !== ''
            && is_file($layout)
            && !is_file($directory . '/' . $layout)
            && !$engine->exists($layout)
        ) {
            $name = $this->findRelativeName($layout, $directory) ?? $name;
        }

        if ($extension === null) {
            return [$name, $extension];
        }

        // The configured extension may be a compound one, like `html.php`.
        $nameExtension = str_ends_with($name, '.' . $extension)
            ? $extension
            : pathinfo($name, PATHINFO_EXTENSION);

        if ($nameExtension === '' || !is_file($directory . '/' . $name)) {
            return [$name, $extension];
        }

        return [substr($name, 0, -strlen('.' . $nameExtension)), $nameExtension];
    }

    /**
     * Compare real paths of parents, so relative, absolute and symlinked paths can match each other.
     */
    protected function findRelativeName(string $file, string $directory): ?string
    {
        $base = realpath($directory);
        $parent = dirname($file);
        $name = basename($file);

        while (realpath($parent) !== $base) {
            if (dirname($parent) === $parent) {
                return null;
            }

            $name = basename($parent) . '/' . $name;
            $parent = dirname($parent);
        }

        return $name;
    }

    public function handleLayout(string $layout, string $ext): string
    {
        if (str_ends_with($layout, $ext)) {
            return $layout;
        }

        return str_replace('.', '/', $layout) . '.' . $ext;
    }
}
