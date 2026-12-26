<?php

declare(strict_types=1);

namespace Vusys\LaravelSmarty\Tests\Plugins;

use Illuminate\Support\Facades\Session;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Smarty\Smarty;
use Throwable;
use Vusys\LaravelSmarty\Plugins\BlockState;
use Vusys\LaravelSmarty\Tests\TestCase;

/**
 * Block plugins like {auth} and {error} push the outer variable onto a stack
 * during the open phase and pop it back during close. If the body throws,
 * Smarty's compiled `while ($_block_repeat) { … }` loop never reaches the
 * close call, so the entry leaks. Under PHP-FPM the worker dies at request
 * end and the leak self-heals; under Octane / Swoole / RoadRunner the
 * closure-static stack survives across requests and grows monotonically.
 *
 * SmartyEngine::get() resets BlockState in a `finally` so the stack is clean
 * between renders regardless of what happened during the previous fetch.
 */
class BlockStateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        BlockState::reset();
    }

    public function test_consecutive_pushes_stack_in_lifo_order(): void
    {
        // The `??=` guard initialises the stack only on first push;
        // pop then unwinds in LIFO order. Replacing `??=` with `=` would
        // wipe the prior entry on each push and we'd lose the bottom
        // frame — pop()'ing twice would return null after the second.
        BlockState::push('layer', 'bottom');
        BlockState::push('layer', 'top');

        $this->assertSame('top', BlockState::pop('layer'));
        $this->assertSame('bottom', BlockState::pop('layer'));
    }

    public function test_unshadow_without_a_frame_leaves_the_variable_alone(): void
    {
        // Rendering another view inside the body resets the stack, so the
        // close phase can find nothing to restore.
        $template = (new Smarty)->createTemplate('string:irrelevant');
        BlockState::shadow($template, 'layer', 'user', 'inner');
        BlockState::reset();

        BlockState::unshadow($template, 'layer', 'user');

        $this->assertSame('inner', $template->getTemplateVars('user'));
    }

    public function test_render_resets_block_state_after_clean_render(): void
    {
        BlockState::push('auth.user', 'leaked-from-elsewhere');

        view('hello', ['name' => 'World'])->render();

        $this->assertFalse(
            BlockState::hasEntries('auth.user'),
            'Stack from before the render must not survive past it.'
        );
    }

    public function test_auth_block_state_clears_after_body_throws(): void
    {
        $this->actingAs($this->stubUser());

        try {
            view('auth_throws')->render();
            $this->fail('Expected the body to throw.');
        } catch (Throwable) {
            // Expected.
        }

        $this->assertFalse(
            BlockState::hasEntries('auth.user'),
            '{auth} body throwing must not leak the outer-$user stack frame past the render boundary.'
        );
    }

    public function test_error_block_state_clears_after_body_throws(): void
    {
        Session::start();
        $errors = (new ViewErrorBag)->put('default', new MessageBag([
            'email' => ['boom'],
        ]));
        Session::put('errors', $errors);

        try {
            view('error_throws')->render();
            $this->fail('Expected the body to throw.');
        } catch (Throwable) {
            // Expected.
        }

        $this->assertFalse(
            BlockState::hasEntries('error.message'),
            '{error} body throwing must not leak the outer-$message stack frame past the render boundary.'
        );
    }
}
