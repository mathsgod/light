<?php

namespace Light\Framework\Tests\Auth;

use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use Light\Framework\App;
use Light\Framework\Database\Sql;
use Light\Framework\Model\User;
use Light\Framework\Model\UserRole;
use Light\Framework\Tests\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class DatabaseRbacTest extends TestCase
{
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

    public function testDirectPermissionsOnExtendedSchemaAndEmptyRoleResults(): void
    {
        $user = User::Create(['username' => 'rbac-direct-test', 'join_date' => '2026-01-01']);
        $user->save();
        Sql::execute('ALTER TABLE `Permission` ADD COLUMN `user_id` INT NULL');
        try {
            Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'report.export']);
            Sql::insert('Permission', ['user_id' => $user->user_id + 1, 'value' => 'report.import']);
            $app = new App();

            self::assertSame(['Everyone'], $user->getRoles());
            self::assertSame(['report.export'], $user->getPermissions($app));
            self::assertTrue($user->can('report.export'));
            self::assertFalse($user->can('report.import'));
            self::assertContains('report.import', $app->getPermissions());
        } finally {
            Sql::execute('ALTER TABLE `Permission` DROP COLUMN `user_id`');
        }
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
