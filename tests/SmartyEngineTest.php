<?php

declare(strict_types=1);

namespace Vusys\LaravelSmarty\Tests;

use Illuminate\Contracts\View\Factory as ViewFactoryContract;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Factory;
use Illuminate\View\ViewException;
use ReflectionMethod;
use RuntimeException;
use Vusys\LaravelSmarty\SmartyEngine;

class SmartyEngineTest extends TestCase
{
    public function test_renders_a_template_with_assigned_variables(): void
    {
        $output = view('hello', ['name' => 'World'])->render();

        $this->assertSame("Hello, World!\n", $output);
    }

    public function test_renders_a_template_with_a_loop(): void
    {
        $output = view('loop', ['items' => ['one', 'two', 'three']])->render();

        $this->assertStringContainsString('<li>one</li>', $output);
        $this->assertStringContainsString('<li>two</li>', $output);
        $this->assertStringContainsString('<li>three</li>', $output);
    }

    public function test_same_basename_views_resolve_to_their_own_directory(): void
    {
        // The engine hands Smarty the absolute path, so FilePlugin skips
        // its template-dir search. Resolving by basename would render the
        // root collision.tpl for both views (first template dir wins).
        $root = view('collision')->render();
        $this->assertStringContainsString('root-collision', $root);

        $admin = view('admin.collision')->render();
        $this->assertStringContainsString('admin-collision', $admin);
        $this->assertStringNotContainsString('root-collision', $admin);

        // Relative {include} names still resolve through the template dirs.
        $this->assertStringContainsString('[nav]', $admin);
    }

    public function test_smarty_takes_precedence_over_blade_when_both_files_exist(): void
    {
        $output = view('welcome', ['message' => 'hi'])->render();

        $this->assertStringStartsWith('smarty:hi', $output);
    }

    public function test_tpl_extension_is_registered_ahead_of_blade(): void
    {
        /** @var Factory $factory */
        $factory = $this->app->make(ViewFactoryContract::class);
        $extensions = $factory->getExtensions();
        $keys = array_keys($extensions);

        $this->assertSame('smarty', $extensions['tpl']);
        $this->assertLessThan(
            array_search('blade.php', $keys, true),
            array_search('tpl', $keys, true),
            'tpl must be registered before blade.php so view() resolves Smarty templates first.'
        );
    }

    public function test_engine_resolver_returns_smarty_engine_instance(): void
    {
        $engine = $this->app['view.engine.resolver']->resolve('smarty');

        $this->assertInstanceOf(SmartyEngine::class, $engine);
    }

    public function test_view_events_fire_for_extends_parents_and_includes(): void
    {
        $events = $this->app['events'];
        $composed = [];
        $created = [];

        $events->listen('composing: *', function ($event, $params) use (&$composed) {
            $composed[] = $params[0]->getName();
        });
        $events->listen('creating: *', function ($event, $params) use (&$created) {
            $created[] = $params[0]->getName();
        });

        $output = view('page', ['msg' => 'ok'])->render();

        $this->assertStringContainsString('[layout-start]', $output);
        $this->assertStringContainsString('[nav]', $output);
        $this->assertStringContainsString('page-content:ok', $output);

        // Entry: fired by Laravel exactly once (Smarty resource skips it).
        $this->assertSame(1, array_count_values($composed)['page'] ?? 0);
        $this->assertSame(1, array_count_values($created)['page'] ?? 0);

        // Parent layout and include: fired by SmartyResource.
        $this->assertContains('layouts.main', $composed);
        $this->assertContains('partials.nav', $composed);
        $this->assertContains('layouts.main', $created);
        $this->assertContains('partials.nav', $created);
    }

    public function test_remap_skips_frames_that_have_no_file(): void
    {
        // PHP calls the callback itself, so its frame has no file or line. It
        // comes before the template's frame in the trace.
        $subject = new class
        {
            /** @return list<never> */
            public function run(): array
            {
                // Not an arrow function: PHP 8.1 rejects `never` on those.
                return array_map(static function (int $n): never {
                    throw new RuntimeException('boom in callback');
                }, [1]);
            }
        };

        try {
            view('throws_in_callback', ['subject' => $subject])->render();
            $this->fail('Expected a ViewException to be thrown');
        } catch (ViewException $e) {
            $this->assertStringEndsWith('throws_in_callback.tpl', $e->getFile());
            $this->assertSame(3, $e->getLine());
            $this->assertStringContainsString('boom in callback', $e->getMessage());
        }
    }

    public function test_remap_falls_back_to_entry_when_compiled_frame_lacks_source_markers(): void
    {
        // A compiled .tpl.php that wasn't produced by LineTrackingCompiler
        // (e.g. a stale compile from a prior install, or a third-party tool)
        // has no /*__SLF*/ header. SourceMap::lookup returns null for those
        // frames, so remapException must skip past and fall back to the
        // entry-path / line 1 ViewException rather than crashing.
        $files = new Filesystem;
        $tplPhp = sys_get_temp_dir().'/laravel-smarty-tests/markerless.tpl.php';
        $files->ensureDirectoryExists(dirname($tplPhp));
        $files->put($tplPhp, '<?php throw new \\RuntimeException("boom from markerless");');

        try {
            require $tplPhp;
            $this->fail('Expected RuntimeException to be thrown');
        } catch (RuntimeException $thrown) {
            // The thrown exception's getFile()/getLine() now point at our
            // markerless .tpl.php file, which is exactly the trace shape
            // remapException sees in real renders.
            $engine = $this->app['view.engine.resolver']->resolve('smarty');
            $remap = (new ReflectionMethod($engine, 'remapException'))
                ->invoke($engine, $thrown, '/abs/views/entry.tpl');

            $this->assertInstanceOf(ViewException::class, $remap);
            $this->assertSame('/abs/views/entry.tpl', $remap->getFile());
            $this->assertSame(1, $remap->getLine());
            $this->assertStringContainsString('boom from markerless', $remap->getMessage());
            $this->assertStringContainsString('/abs/views/entry.tpl', $remap->getMessage());
        } finally {
            $files->delete($tplPhp);
        }
    }
}
