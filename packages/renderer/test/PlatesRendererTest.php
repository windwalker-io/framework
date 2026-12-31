<?php

declare(strict_types=1);

namespace Windwalker\Renderer\Test;

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Windwalker\Renderer\PlatesRenderer;
use Windwalker\Test\Traits\DOMTestTrait;

/**
 * Test class of PlatesRenderer
 *
 * @since 2.0.9
 */
class PlatesRendererTest extends TestCase
{
    use DOMTestTrait;

    /**
     * Test instance.
     *
     * @var  PlatesRenderer
     */
    protected $instance;

    /**
     * Property path.
     *
     * @var  string
     */
    protected static $path;

    #[Before]
    protected function createRenderer(): void
    {
        static::$path = realpath(__DIR__ . '/Tmpl/plates');

        if (!static::$path) {
            throw new RuntimeException('Path not exists');
        }

        $this->instance = new PlatesRenderer(['paths' => [static::$path]]);
    }

    #[Test]
    public function handleLayoutAppendsExtensionAndConvertsDots(): void
    {
        self::assertSame('foo/bar.phtml', $this->instance->handleLayout('foo.bar', 'phtml'));
    }

    #[Test]
    public function handleLayoutKeepsLayoutAlreadyEndingWithExtension(): void
    {
        self::assertSame('profile.phtml', $this->instance->handleLayout('profile.phtml', 'phtml'));
    }

    #[Test]
    public function renderResolvesFileNamesAndDirectoryPrefixedNames(): void
    {
        $root = sys_get_temp_dir() . '/' . uniqid('ww-plates-', true);
        $files = [
            'views/hello.php' => 'full',
            'views/hello.php.phtml' => 'suffixed',
            'views/profile.phtml' => 'outer',
            'views/views/profile.phtml' => 'nested',
            'views/page.html.php' => '<?php $this->layout(\'layout\') ?>page',
            'views/layout.html.php' => '[<?= $this->section(\'content\') ?>]',
        ];

        mkdir($root . '/views/views', 0777, true);

        foreach ($files as $file => $content) {
            file_put_contents($root . '/' . $file, $content);
        }

        $cwd = getcwd();
        chdir($root);

        try {
            $render = fn(string $layout, string $dir) => $this->instance->render($layout, [], ['base_dir' => $dir]);

            self::assertSame('full', $render('hello.php', 'views'));
            self::assertSame('nested', $render('views/profile', 'views'));
            self::assertSame('full', $render($root . '/views/hello.php', $root . '/views/'));
            self::assertSame('full', $render($root . '/views/hello.php', 'views'));
            self::assertSame('full', $render('views/hello.php', $root . '/views'));
            self::assertSame(
                '[page]',
                $this->instance->render('page.html.php', [], ['base_dir' => 'views', 'file_extensions' => ['html.php']])
            );
        } finally {
            chdir($cwd);

            foreach (array_keys($files) as $file) {
                unlink($root . '/' . $file);
            }

            rmdir($root . '/views/views');
            rmdir($root . '/views');
            rmdir($root);
        }
    }

    #[Test]
    public function renderProfileTemplateWithLayoutAndData(): void
    {
        $html = $this->instance->render('profile', ['name' => 'Tony Stark']);

        $expect = <<<HTML
<html>
<head>
    <title>User Profile</title>
</head>
<body>

<img src="logo.png">

<div id="page">
    <h1>Welcome!</h1>
<p>Hello Tony Stark</p>
</div>

<div id="sidebar">
        <ul>
    <li><a href="/link">Example Link</a></li>
    <li><a href="/link">Example Link</a></li>
    <li><a href="/link">Example Link</a></li>
    <li><a href="/link">Example Link</a></li>
    <li><a href="/link">Example Link</a></li>
</ul>
    </div>

</body>
</html>
HTML;

        self::assertDomStringEqualsDomString($expect, $html);
    }
}
