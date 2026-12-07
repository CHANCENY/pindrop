<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Simp\Pindrop\Database\CurrentUserResolver;
use Simp\Pindrop\Database\DatabasePermissionException;
use Simp\Pindrop\Database\DatabasePermissionGuard;
use Simp\Pindrop\Database\PluginTableRegistry;
use Simp\Pindrop\Entity\User\User;

final class DatabasePermissionGuardLogsTest extends TestCase
{
    private mixed $originalCoreTablePermission;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalCoreTablePermission = $_ENV['DB_ALLOWED_NONE_ADMIN_CORE_TABLES_READ'] ?? null;
        $_ENV['DB_ALLOWED_NONE_ADMIN_CORE_TABLES_READ'] = '0';
    }

    protected function tearDown(): void
    {
        CurrentUserResolver::reset();
        DatabasePermissionGuard::bypass(false);

        if ($this->originalCoreTablePermission === null) {
            unset($_ENV['DB_ALLOWED_NONE_ADMIN_CORE_TABLES_READ']);
        } else {
            $_ENV['DB_ALLOWED_NONE_ADMIN_CORE_TABLES_READ'] = $this->originalCoreTablePermission;
        }

        parent::tearDown();
    }

    public function testLogViewPermissionAllowsReadingCoreLogs(): void
    {
        $this->registerModeratorWithLogViewPermission();

        $guard = new DatabasePermissionGuard(new CurrentUserResolver(), new PluginTableRegistry());
        $guard->authorize('select', 'logs');

        self::expectNotToPerformAssertions();
    }

    public function testLogViewPermissionDoesNotAllowWritingCoreLogs(): void
    {
        $this->registerModeratorWithLogViewPermission();
        $guard = new DatabasePermissionGuard(new CurrentUserResolver(), new PluginTableRegistry());

        $this->expectException(DatabasePermissionException::class);
        $guard->authorize('insert', 'logs');
    }

    public function testLogClearPermissionAllowsDeletingCoreLogs(): void
    {
        $this->registerModeratorWithPermissions(['can_view_system_logs', 'can_clear_system_logs']);
        $guard = new DatabasePermissionGuard(new CurrentUserResolver(), new PluginTableRegistry());

        $guard->authorize('delete', 'logs');

        self::expectNotToPerformAssertions();
    }

    public function testLogViewPermissionDoesNotAllowDeletingCoreLogs(): void
    {
        $this->registerModeratorWithLogViewPermission();
        $guard = new DatabasePermissionGuard(new CurrentUserResolver(), new PluginTableRegistry());

        $this->expectException(DatabasePermissionException::class);
        $guard->authorize('delete', 'logs');
    }

    private function registerModeratorWithLogViewPermission(): void
    {
        $this->registerModeratorWithPermissions(['can_view_system_logs']);
    }

    private function registerModeratorWithPermissions(array $permissions): void
    {
        $user = $this->createStub(User::class);
        $user->method('getRole')->willReturn('moderator');
        $user->method('hasPermission')->willReturnCallback(
            static fn(string $permission): bool => in_array($permission, $permissions, true)
        );
        $user->method('getPermissions')->willReturn($permissions);

        CurrentUserResolver::register(static fn(): User => $user);
    }
}
