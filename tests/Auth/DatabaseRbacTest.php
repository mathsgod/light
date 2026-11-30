<?php

namespace Light\Framework\Tests\Auth;

use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use Light\Framework\App;
use Light\Framework\Auth\Service;
use Light\Framework\Database\Sql;
use Light\Framework\Model\User;
use Light\Framework\Model\UserRole;
use Light\Framework\Tests\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class DatabaseRbacTest extends TestCase
{
    public function testCyclicRoleRecordDoesNotPreventLaterRolesFromLoading(): void
    {
        Sql::insert('Role', ['name' => 'Users', 'child' => 'Power Users']);
        Sql::insert('Role', ['name' => 'Test Role', 'child' => 'Users']);

        $rbac = (new App())->getRbac();

        self::assertFalse($rbac->getRole('Users')->hasDescendant('Power Users'));
        self::assertTrue($rbac->getRole('Test Role')->hasDescendant('Users'));
    }

    public function testConfiguredRolePermissionsIncludeInheritedGrantsOnlyFromYaml(): void
    {
        Sql::insert('Permission', ['role' => 'Power Users', 'value' => 'report.export']);
        Sql::insert('Permission', ['role' => 'Users', 'value' => 'report.export']);
        $app = new App();

        foreach (['Administrators', 'Power Users'] as $name) {
            $role = \Light\Framework\Model\Role::LoadByRole($app->getRbac()->getRole($name));
            self::assertContains('role.getUser', $role->getConfiguredPermissions($app));
            self::assertContains('report.export', $role->getPermissions());
            self::assertNotContains('report.export', $role->getConfiguredPermissions($app));
            self::assertContains('report.export', $role->getInheritedPermissions());
        }

        $powerUsers = \Light\Framework\Model\Role::LoadByRole($app->getRbac()->getRole('Power Users'));
        self::assertContains('report.export', $powerUsers->getPermissions(false));
        self::assertNotContains('report.export', $powerUsers->getConfiguredPermissions($app, false));
        self::assertContains('role.getUser', $powerUsers->getConfiguredPermissions($app, false));
    }

    public function testRoleReadsAreSharedWithinARequestAndRefreshedOnTheNextRequest(): void
    {
        $user = User::Create(['username' => 'rbac-test', 'join_date' => '2026-01-01']);
        $user->save();
        $assignment = UserRole::Create(['user_id' => $user->user_id, 'role' => 'Power Users']);
        $assignment->save();
        $app = new App();

        $handler = new class($app, $user, $assignment->user_role_id) implements RequestHandlerInterface {
            public function __construct(
                private App $app,
                private User $user,
                private int $assignmentId,
            ) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                TestCase::assertSame(['Power Users'], $this->user->getRoles());

                // An external write does not invalidate this request's role read.
                Sql::execute('DELETE FROM `UserRole` WHERE `user_role_id` = ?', [$this->assignmentId]);
                TestCase::assertTrue($this->app->getRbac()->getUser($this->user->user_id)?->can('user.update'));
                TestCase::assertSame(['Power Users'], $this->user->getRoles());

                return new EmptyResponse();
            }
        };
        $app->process(new ServerRequest(), $handler);

        self::assertSame(['Everyone'], $user->getRoles());
        self::assertNull($app->getRbac()->getUser($user->user_id));
    }

    public function testDirectPermissionsCanBeGrantedAndRevokedForOneUser(): void
    {
        $user = User::Create(['username' => 'rbac-direct-test', 'join_date' => '2026-01-01']);
        $user->save();
        $other = User::Create(['username' => 'rbac-other-test', 'join_date' => '2026-01-01']);
        $other->save();
        $app = new App();
        $auth = $this->createStub(Service::class);
        $auth->method('isLogged')->willReturn(true);
        $auth->method('isAllowed')->willReturn(true);
        $app->setAuthServiceFactory(fn () => $auth);
        $app->process(new ServerRequest(), new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new EmptyResponse();
            }
        });
        $mutate = static function (string $mutation, int $id) use ($app): void {
            $query = "mutation { {$mutation}(user_id: {$id}, value: \"report.export\") }";
            $result = $app->execute((new ServerRequest())->withParsedBody(['query' => $query]))->toArray();
            self::assertSame(['data' => [$mutation => true]], $result);
        };

        self::assertFalse($user->can('report.export'));
        $mutate('addUserPermission', $user->user_id);
        $mutate('addUserPermission', $user->user_id);
        self::assertSame(['Everyone'], $user->getRoles());
        self::assertSame(['report.export'], $user->getPermissions($app));
        self::assertTrue($user->can('report.export'));
        self::assertFalse($other->can('report.export'));
        self::assertContains('report.export', $app->getPermissions());

        $mutate('addUserPermission', $other->user_id);
        $mutate('removeUserPermission', $user->user_id);
        $mutate('removeUserPermission', $user->user_id);
        self::assertFalse($user->can('report.export'));
        self::assertTrue($other->can('report.export'));
    }

    public function testModelWritesInvalidatePreviouslyLoadedRoles(): void
    {
        $user = User::Create(['username' => 'rbac-write-test', 'join_date' => '2026-01-01']);
        $user->save();
        $app = new App();
        $app->process(new ServerRequest(), new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new EmptyResponse();
            }
        });
        self::assertNull($app->getRbac()->getUser($user->user_id));

        $assignment = UserRole::Create(['user_id' => $user->user_id, 'role' => 'Power Users']);
        $assignment->save();
        self::assertTrue($user->can('user.update'));

        $assignment->delete();
        self::assertFalse($user->can('user.update'));
    }
}
