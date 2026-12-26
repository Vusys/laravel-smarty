<?php

declare(strict_types=1);

namespace Vusys\LaravelSmarty\Tests\Plugins;

use Illuminate\Support\Facades\Session;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Smarty\Smarty;
use Throwable;
use Vusys\LaravelSmarty\SmartyFactory;
use Vusys\LaravelSmarty\Tests\TestCase;

/**
 * {auth} and {error} bind a variable for their body. With `error_unassigned`
 * on, reading the outer value must not fail when there is none, and the
 * variable must be unassigned again after the block (#74).
 */
class BlockVariableTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SmartyFactory::configure(static function (Smarty $smarty): void {
            $smarty->error_unassigned = true;
        });

        $this->actingAs($this->stubUser());

        Session::start();
        Session::put('errors', (new ViewErrorBag)->put('default', new MessageBag(['email' => ['boom']])));
    }

    #[DataProvider('blocks')]
    public function test_the_block_renders_without_an_outer_variable(string $block, string $variable, string $body): void
    {
        $this->assertStringContainsString($body, view("{$block}_only")->render());
    }

    #[DataProvider('blocks')]
    public function test_the_variable_is_unassigned_again_after_the_block(string $block, string $variable, string $body): void
    {
        try {
            view("{$block}_then_{$variable}")->render();
        } catch (Throwable $e) {
            $this->assertStringContainsString("Undefined variable \${$variable}", $e->getMessage());

            return;
        }

        $this->fail("Expected {\${$variable}} after the block to fail as undefined.");
    }

    #[DataProvider('blocks')]
    public function test_an_outer_null_is_restored_as_assigned(string $block, string $variable, string $body): void
    {
        $output = view("{$block}_then_{$variable}", [$variable => null])->render();

        $this->assertStringContainsString("{$body}after=", $output);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function blocks(): iterable
    {
        yield '{auth}' => ['auth', 'user', 'inside=1'];
        yield '{error}' => ['error', 'message', 'inside=boom'];
    }
}
