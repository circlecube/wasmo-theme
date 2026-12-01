<?php

namespace Circlecube\WasmoTheme\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

class ReservedHandlesTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\when('add_filter')->justReturn(true);
        Functions\when('add_action')->justReturn(true);
        Functions\when('apply_filters')->returnArg(2);
        Functions\when('__')->returnArg(1);
        // Approximation of sanitize_title() for slug-shaped input.
        Functions\when('sanitize_title')->alias(function ($title) {
            $title = strtolower($title);
            $title = preg_replace('/[^a-z0-9_\-]+/', '-', $title);
            return trim($title, '-');
        });
        require_once dirname(__DIR__, 2) . '/includes/functions-reserved-handles.php';
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_subdomain_apps_are_reserved(): void {
        $this->assertTrue(wasmo_is_reserved_handle('play'));
        $this->assertTrue(wasmo_is_reserved_handle('shelflife'));
        $this->assertTrue(wasmo_is_reserved_handle('www'));
    }

    public function test_case_and_slug_variants_are_reserved(): void {
        $this->assertTrue(wasmo_is_reserved_handle('Play'));
        $this->assertTrue(wasmo_is_reserved_handle('ShelfLife.'));
        $this->assertTrue(wasmo_is_reserved_handle(' play '));
    }

    public function test_normal_handles_are_allowed(): void {
        $this->assertFalse(wasmo_is_reserved_handle('evan'));
        $this->assertFalse(wasmo_is_reserved_handle('player'));
        $this->assertFalse(wasmo_is_reserved_handle('play-time'));
        $this->assertFalse(wasmo_is_reserved_handle(''));
    }

    public function test_illegal_user_logins_merges_list(): void {
        $logins = wasmo_illegal_user_logins(['existing']);
        $this->assertContains('existing', $logins);
        $this->assertContains('play', $logins);
        $this->assertContains('shelflife', $logins);
    }

    public function test_new_user_never_gets_reserved_slug(): void {
        $data = wasmo_pre_insert_user_data_reserved(['user_nicename' => 'play'], false);
        $this->assertSame('play-user', $data['user_nicename']);

        // Existing users are left alone.
        $data = wasmo_pre_insert_user_data_reserved(['user_nicename' => 'play'], true);
        $this->assertSame('play', $data['user_nicename']);
    }
}
