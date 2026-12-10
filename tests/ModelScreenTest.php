<?php

namespace Light\Framework\Tests;

use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use Light\Framework\App;
use Light\Framework\Auth\Service;
use Light\Framework\Database\Sql;
use Light\Framework\Model\User;
use Light\Framework\Screen\ScreenProvider;
use Light\Framework\Tests\Fixtures\Customer;
use Light\Framework\Tests\Fixtures\CustomerController;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class ModelScreenTest extends TestCase
{
    private array $addedColumns = [];
    private bool $customerTable = false;

    protected function tearDown(): void
    {
        try {
            foreach ($this->addedColumns as [$table, $column]) {
                Sql::execute('ALTER TABLE ' . Sql::identifier($table) . ' DROP COLUMN ' . Sql::identifier($column));
            }
            if ($this->customerTable) {
                Sql::execute('DROP TABLE Customer');
            }
            \Light\Db\Database::getDefault()->clearMetadata();
        } finally {
            parent::tearDown();
        }
    }

    public function testSystemValueScreensRequireTheMatchingPermission(): void
    {
        $user = User::Create(['username' => 'screen-test', 'join_date' => '2026-01-01']);
        $user->save();
        Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'system_value.list']);

        $app = new App();
        $app->getRevisionRegistry()->register(User::class, ['first_name', 'last_name'], ['first_name']);
        Sql::execute('CREATE TABLE Customer (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, first_name VARCHAR(100), last_name VARCHAR(100))');
        $this->customerTable = true;
        $app->getSchemaFactory()->addQueryProviderFactory(new class implements \TheCodingMachine\GraphQLite\QueryProviderFactoryInterface {
            public function create(\TheCodingMachine\GraphQLite\FactoryContext $context): \TheCodingMachine\GraphQLite\QueryProviderInterface
            {
                $container = new \League\Container\Container();
                $container->add(CustomerController::class);
                return new \TheCodingMachine\GraphQLite\AggregateControllerQueryProvider(
                    [CustomerController::class],
                    $context->getFieldsBuilder(),
                    $container,
                );
            }
        });
        $app->getCustomFieldRegistry()->register('Customer', Customer::class, 'Customer', 'CreateCustomerInput', 'UpdateCustomerInput');
        $app->getScreenRegistry()->register(new class implements ScreenProvider {
            public function model(): string
            {
                return 'Customer';
            }

            public function screen(string $mode): ?array
            {
                return [
                    'permission' => 'customer.manage',
                    'fields' => [
                        'first_name' => ['label' => 'First name'],
                        'last_name' => ['label' => 'Last name'],
                    ],
                    'blocks' => [[
                        'type' => $mode === 'view' ? 'view' : 'form',
                        'fields' => ['first_name', 'last_name'],
                        'customFields' => true,
                    ]],
                ];
            }
        });
        $auth = $this->createStub(Service::class);
        $auth->method('isLogged')->willReturn(true);
        $auth->method('isAllowed')->willReturnCallback(fn (string $right) => $user->isGranted($app, $right));
        $auth->method('getUser')->willReturn($user);
        $app->setAuthServiceFactory(fn () => $auth);
        $app->process(new ServerRequest(), new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new EmptyResponse();
            }
        });

        $query = static function (string $mode, string $model = 'SystemValue') use ($app): array {
            $request = (new ServerRequest())->withParsedBody([
                'query' => '{ app { modelScreen(model: "' . $model . '", mode: "' . $mode . '") } }',
            ]);
            return $app->execute($request)->toArray();
        };

        Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'custom_field.add']);
        Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'custom_field.list']);
        $execute = static fn (string $query) => $app->execute(
            (new ServerRequest())->withParsedBody(['query' => $query])
        )->toArray(\GraphQL\Error\DebugFlag::INCLUDE_DEBUG_MESSAGE);
        foreach (['revision.read', 'revision.restore'] as $right) {
            Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => $right]);
        }
        $user->bind(['first_name' => 'Original', 'last_name' => 'Family'])->save();
        $user->bind(['first_name' => 'Updated'])->save();
        $history = $app->getContainer()->get(\Light\Framework\Controller\RevisionController::class);
        $revision = $history->getRevisionsByModel(User::class, $user->user_id, $app, $user)[0];
        self::assertSame(['first_name' => 'Original', 'last_name' => 'Family'], $revision->getContent());
        self::assertSame(['first_name' => 'Updated'], $revision->getDelta());
        self::assertSame(['first_name'], $revision->getRestorableFields());
        try {
            $history->restoreRevision($revision->getRevisionId(), ['last_name'], $app, $user);
            self::fail('Expected a read-only revision field to be rejected.');
        } catch (\GraphQL\Error\UserError $error) {
            self::assertSame('One or more selected fields cannot be restored.', $error->getMessage());
        }
        self::assertTrue($history->restoreRevision($revision->getRevisionId(), ['first_name'], $app, $user));
        self::assertSame('Original', User::Get($user->user_id)->first_name);
        foreach (['Role' => 'description', 'Customer' => 'remark'] as $model => $name) {
            $created = $execute('mutation { addCustomField(data: {model: "' . $model . '", name: "' . $name . '", label: "Extra information", type: "text", default_value: "Default text"}) }');
            self::assertArrayNotHasKey('errors', $created, json_encode($created));
            $this->addedColumns[] = [$model, $name];
            self::assertContains($name, array_column(Sql::columns($model), 'name'));
            $id = (int) $created['data']['addCustomField'];
            self::assertSame(['data' => ['listCustomField' => ['data' => [['default_value' => 'Default text']]]]], $execute(
                '{ listCustomField(filters: {custom_field_id: ' . $id . '}) { data(limit: 1) { default_value } } }'
            ));
        }
        $models = $execute('{ app { customFieldModels } }');
        self::assertNotContains('User', $models['data']['app']['customFieldModels']);
        self::assertContains('Role', $models['data']['app']['customFieldModels']);
        $retired = $execute('mutation { addCustomField(data: {model: "User", name: "remark", label: "Extra information", type: "text"}) }');
        self::assertSame('Use Model Definition to add virtual fields to this model.', $retired['errors'][0]['message']);
        Sql::execute('ALTER TABLE User ADD COLUMN remark TEXT NULL');
        $this->addedColumns[] = ['User', 'remark'];
        Sql::execute('UPDATE User SET remark = ? WHERE user_id = ?', ['Legacy data', $user->user_id]);
        Sql::insert('CustomField', ['model' => 'User', 'name' => 'remark', 'label' => 'Extra information', 'type' => 'text']);
        Sql::insert('CustomField', [
            'model' => 'User', 'name' => 'legacy_formula', 'label' => 'Legacy formula',
            'virtual' => 1, 'expression' => 'username', 'output_type' => 'string',
        ]);
        \Light\Db\Database::getDefault()->clearMetadata();
        $duplicate = $execute('mutation { addCustomField(data: {model: "User", name: "username", label: "Existing", type: "text"}) }');
        self::assertArrayHasKey('errors', $duplicate);
        $reserved = $execute('mutation { addCustomField(data: {model: "User", name: "roles", label: "Existing", type: "text"}) }');
        self::assertArrayHasKey('errors', $reserved);

        Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'customer.manage']);
        Sql::insert('CustomField', ['model' => 'Customer', 'name' => 'missing_column', 'label' => 'Missing', 'type' => 'text']);
        foreach (['add', 'edit', 'view'] as $mode) {
            $result = $query($mode, 'Customer');
            self::assertArrayNotHasKey('errors', $result, json_encode($result));
            self::assertSame(['first_name', 'last_name', 'remark'], $result['data']['app']['modelScreen']['blocks'][0]['fields']);
        }
        $customer = $execute('mutation { addCustomer(data: {first_name: "Chris", last_name: "Chan", remark: "New"}) }');
        self::assertArrayNotHasKey('errors', $customer, json_encode($customer));
        $customerId = (int) $customer['data']['addCustomer'];
        self::assertSame('New', Sql::rows('SELECT remark FROM Customer WHERE id = ?', [$customerId])[0]['remark']);
        self::assertSame(['data' => ['updateCustomer' => true]], $execute(
            'mutation { updateCustomer(id: ' . $customerId . ', data: {remark: "Updated"}) }'
        ));
        self::assertSame(['data' => ['customer' => ['first_name' => 'Chris', 'last_name' => 'Chan', 'remark' => 'Updated']]], $execute(
            '{ customer(id: ' . $customerId . ') { first_name last_name remark } }'
        ));

        $index = $query('index');
        self::assertArrayNotHasKey('errors', $index, json_encode($index));
        $indexScreen = $index['data']['app']['modelScreen'];
        self::assertSame(1, $indexScreen['schemaVersion']);
        Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'permission.list']);
        Sql::insert('Permission', ['role' => 'Users', 'value' => 'screen.test']);
        $permissionScreen = $query('index', 'Permission');
        self::assertArrayNotHasKey('errors', $permissionScreen, json_encode($permissionScreen));
        self::assertSame(['role', 'username', 'value'], $permissionScreen['data']['app']['modelScreen']['blocks'][0]['columns']);
        self::assertTrue($permissionScreen['data']['app']['modelScreen']['blocks'][0]['fields']['username']['searchable']);

        $grants = $app->execute((new ServerRequest())->withParsedBody([
            'query' => '{ listPermission { data { role username value } } }',
        ]))->toArray();
        self::assertArrayNotHasKey('errors', $grants, json_encode($grants));
        self::assertContains(['role' => null, 'username' => 'screen-test', 'value' => 'permission.list'], $grants['data']['listPermission']['data']);
        self::assertContains(['role' => 'Users', 'username' => null, 'value' => 'screen.test'], $grants['data']['listPermission']['data']);

        $filterGrants = static function (string $username) use ($app): array {
            $result = $app->execute((new ServerRequest())->withParsedBody([
                'query' => 'query ($filters: mixed!) { listPermission(filters: $filters) { data { username } } }',
                'variables' => ['filters' => ['username' => ['contains' => $username]]],
            ]))->toArray(\GraphQL\Error\DebugFlag::INCLUDE_DEBUG_MESSAGE);
            self::assertArrayNotHasKey('errors', $result, json_encode($result));
            return array_column($result['data']['listPermission']['data'], 'username');
        };
        self::assertSame(['screen-test'], array_values(array_unique($filterGrants('reen-te'))));
        self::assertSame([], $filterGrants('missing-user'));

        self::assertSame([
            'type' => 'table',
            'model' => 'SystemValue',
            'columns' => ['name', 'value'],
            'actions' => ['view', 'edit', 'delete'],
        ], $indexScreen['blocks'][0]);

        $view = $query('view');
        self::assertArrayNotHasKey('errors', $view, json_encode($view));
        $valueView = $view['data']['app']['modelScreen'];
        self::assertSame(1, $valueView['schemaVersion']);
        self::assertSame('multiline', $valueView['fields']['value']['display']);
        self::assertSame([['type' => 'view', 'fields' => ['name', 'value']]], $valueView['blocks']);

        self::assertArrayHasKey('errors', $query('add'));
        self::assertArrayHasKey('errors', $query('edit'));
        Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'system_value.update']);
        $valueEdit = $query('edit');
        self::assertArrayNotHasKey('errors', $valueEdit, json_encode($valueEdit));
        $valueEditScreen = $valueEdit['data']['app']['modelScreen'];
        self::assertSame(1, $valueEditScreen['schemaVersion']);
        self::assertTrue($valueEditScreen['fields']['value']['autogrow']);
        self::assertSame([['type' => 'form', 'fields' => ['name', 'value'], 'submitMode' => 'all']], $valueEditScreen['blocks']);
        self::assertArrayHasKey('errors', $query('add', 'User'));

        Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'user.create']);
        $addUser = $query('add', 'User');
        self::assertArrayNotHasKey('errors', $addUser, json_encode($addUser));
        $definition = $addUser['data']['app']['modelScreen'];
        self::assertSame('user_id', $definition['idField']);
        self::assertSame('passwordPolicy', $definition['fields']['password']['validationSource']);
        self::assertSame(['Users'], $definition['fields']['roles']['default']);
        self::assertArrayNotHasKey('remark', $definition['fields']);
        $created = $execute('mutation { addUser(data: {username: "dynamic-fields", first_name: "Dynamic", email: "dynamic@example.test", password: "Test@1234", remark: "New"}) }');
        self::assertArrayHasKey('errors', $created);
        $created = $execute('mutation { addUser(data: {username: "dynamic-fields", first_name: "Dynamic", email: "dynamic@example.test", password: "Test@1234"}) }');
        self::assertArrayNotHasKey('errors', $created, json_encode($created));
        self::assertArrayNotHasKey('permission', $definition);
        self::assertArrayHasKey('errors', $query('edit', 'User'));

        Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'user.update']);
        self::assertArrayHasKey('errors', $execute(
            'mutation { updateUser(id: ' . $user->user_id . ', data: {remark: "Updated"}) }'
        ));
        self::assertSame('Legacy data', Sql::rows('SELECT remark FROM User WHERE user_id = ?', [$user->user_id])[0]['remark']);
        $editUser = $query('edit', 'User');
        self::assertArrayNotHasKey('errors', $editUser, json_encode($editUser));
        $definition = $editUser['data']['app']['modelScreen'];
        $fields = $definition['blocks'][0]['fields'];
        self::assertContains('username', $fields);
        self::assertNotContains('password', $fields);
        self::assertNotContains('roles', $fields);
        self::assertSame($fields, array_merge(...array_column($definition['blocks'][0]['groups'], 'fields')));

        self::assertArrayHasKey('errors', $query('add', 'Role'));
        Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'role.add']);
        $addRole = $query('add', 'Role');
        self::assertArrayNotHasKey('errors', $addRole, json_encode($addRole));
        $definition = $addRole['data']['app']['modelScreen'];
        self::assertSame(['name', 'childs', 'custom:description'], $definition['blocks'][0]['fields']);
        $role = $execute('mutation { addRole(data: {name: "Regional", childs: ["Users"], customFields: {description: "Regional access"}}) }');
        self::assertSame(['data' => ['addRole' => true]], $role);
        self::assertSame('Regional access', Sql::rows('SELECT description FROM Role WHERE name = ?', ['Regional'])[0]['description']);
        self::assertSame('roles', $definition['fields']['childs']['optionsSource']);
        self::assertSame(['Users'], $definition['fields']['childs']['default']);

        self::assertArrayHasKey('errors', $query('index', 'UserLog'));
        $resolveRoute = static function (string $path) use ($app): array {
            return $app->execute((new ServerRequest())->withParsedBody([
                'query' => 'query ($path: String!) { app { resolveScreenRoute(path: $path) } }',
                'variables' => ['path' => $path],
            ]))->toArray();
        };
        $registry = $app->getScreenRegistry();
        $registry->registerRoutePrefix('/Reports');
        $registry->registerRoute('/Reports', 'Reports', 'UserLog', 'index',
            ['kind' => 'collection', 'path' => ['app', 'listUserLog']], 'user_log.list');
        $registry->registerRoute('/Reports/login-history', 'Login history', 'UserLog', 'index',
            ['kind' => 'collection', 'path' => ['app', 'listUserLog']], 'user_log.list');
        $path = '/Reports/login-history';
        self::assertSame(['data' => ['app' => ['resolveScreenRoute' => null]]], $resolveRoute($path));
        Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'user_log.list']);
        $userLog = $query('index', 'UserLog');
        self::assertArrayNotHasKey('errors', $userLog, json_encode($userLog));
        $definition = $userLog['data']['app']['modelScreen'];
        $resolved = $resolveRoute($path);
        self::assertArrayNotHasKey('errors', $resolved, json_encode($resolved));
        self::assertSame([
            'title' => 'Login history',
            'dataSource' => ['kind' => 'collection', 'path' => ['app', 'listUserLog']],
            'screen' => $definition,
        ], $resolved['data']['app']['resolveScreenRoute']);
        self::assertSame(['data' => ['app' => ['resolveScreenRoute' => null]]], $resolveRoute('/Reports/unknown'));

        self::assertSame('Reports', $resolveRoute('/Reports/')['data']['app']['resolveScreenRoute']['title']);
        self::assertSame('Login history', $resolveRoute('/Reports/login-history')['data']['app']['resolveScreenRoute']['title']);
        self::assertSame('login_dt:desc', $definition['blocks'][0]['sortBy']);
        self::assertSame('equals', $definition['fields']['userlog_id']['searchMethod']);
        self::assertSame('date', $definition['fields']['last_access_time']['searchType']);
        self::assertSame(['SUCCESS', 'FAIL'], array_column($definition['fields']['result']['searchOptions'], 'value'));

        $embeddedLog = $query('user', 'UserLog');
        self::assertArrayNotHasKey('errors', $embeddedLog, json_encode($embeddedLog));
        $embedded = $embeddedLog['data']['app']['modelScreen'];
        self::assertSame(['userlog_id', 'login_dt', 'last_access_time', 'logout_dt', 'result', 'user_agent'], $embedded['blocks'][0]['columns']);
        self::assertSame($definition['fields']['result'], $embedded['fields']['result']);

        self::assertArrayHasKey('errors', $query('view', 'User'));
        Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'user.view']);
        $userView = $query('view', 'User');
        self::assertArrayNotHasKey('errors', $userView, json_encode($userView));
        $viewScreen = $userView['data']['app']['modelScreen'];
        self::assertSame(1, $viewScreen['schemaVersion']);
        $tabs = $viewScreen['blocks'][0]['items'];
        self::assertNotContains('remark', $tabs[0]['blocks'][0]['items'][0]['blocks'][0]['fields']);
        self::assertSame(['overview', 'userlog', 'eventlog'], array_column($tabs, 'id'));
        self::assertSame([7, 5], array_column($tabs[0]['blocks'][0]['items'], 'md'));
        self::assertSame('user_log.list', $tabs[1]['permission']);
        self::assertSame('event_log.list', $tabs[2]['permission']);

        self::assertArrayHasKey('errors', $query('index', 'User'));
        Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'user.list']);
        self::assertArrayHasKey('errors', $execute('{ app { users { data { remark } } } }'));
        self::assertArrayHasKey('errors', $execute('{ app { users { data { legacy_formula } } } }'));
        self::assertArrayHasKey('errors', $execute('{ listUser { data { remark } } }'));
        $userIndex = $query('index', 'User');
        self::assertArrayNotHasKey('errors', $userIndex, json_encode($userIndex));
        $definition = $userIndex['data']['app']['modelScreen'];
        self::assertSame('user_id', $definition['idField']);
        self::assertSame(['username', 'first_name', 'email', 'phone', 'join_date', 'has2FA'], $definition['blocks'][0]['columns']);
        self::assertSame('date', $definition['fields']['join_date']['searchType']);
        $userIndexLayout = $query('index-layout', 'User');
        self::assertArrayNotHasKey('errors', $userIndexLayout, json_encode($userIndexLayout));
        $userIndexTabs = $userIndexLayout['data']['app']['modelScreen']['blocks'][0];
        self::assertSame('tabs', $userIndexTabs['type']);
        self::assertSame('tab', $userIndexTabs['routeQuery']);
        self::assertSame(['active', 'inactive'], array_column($userIndexTabs['items'], 'id'));
        self::assertSame(['status' => 0], $userIndexTabs['items'][0]['blocks'][0]['filters']);
        self::assertSame(['status' => 1], $userIndexTabs['items'][1]['blocks'][0]['filters']);

        self::assertArrayHasKey('errors', $query('index', 'System'));
        Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'system.index']);
        $system = $query('index', 'System');
        self::assertArrayNotHasKey('errors', $system, json_encode($system));
        $definition = $system['data']['app']['modelScreen'];
        self::assertArrayNotHasKey('idField', $definition);
        self::assertSame('card', $definition['blocks'][0]['type']);
        self::assertContains('memoryAvailable', $definition['blocks'][0]['blocks'][0]['fields']);
        self::assertSame('server', $definition['blocks'][1]['source']);
        self::assertSame(['name', 'value'], array_column($definition['blocks'][1]['columns'], 'name'));
        $systemPath = '/Reports/system/overview';
        $registry->registerRoute($systemPath, 'Server', 'System', 'index',
            ['kind' => 'record', 'path' => ['system']], 'system.server');
        self::assertSame(['data' => ['app' => ['resolveScreenRoute' => null]]], $resolveRoute($systemPath));
        Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'system.server']);
        $overview = $resolveRoute($systemPath);
        self::assertArrayNotHasKey('errors', $overview, json_encode($overview));
        self::assertSame([
            'title' => 'Server',
            'dataSource' => ['kind' => 'record', 'path' => ['system']],
            'screen' => $definition,
        ], $overview['data']['app']['resolveScreenRoute']);

        self::assertArrayHasKey('errors', $query('general', 'SystemSettings'));
        Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'system.setting']);
        $general = $query('general', 'SystemSettings');
        $security = $query('security', 'SystemSettings');
        self::assertArrayNotHasKey('errors', $security, json_encode($security));
        $securityScreen = $security['data']['app']['modelScreen'];
        self::assertSame('checkbox', $securityScreen['fields']['webauthn_enabled']['input']);
        self::assertSame('1', $securityScreen['fields']['webauthn_enabled']['default']);
        self::assertSame('0', $securityScreen['fields']['skip_route_guard_check']['default']);
        self::assertSame($securityScreen['blocks'][0]['fields'], array_merge(...array_column($securityScreen['blocks'][0]['groups'], 'fields')));
        self::assertArrayNotHasKey('errors', $general, json_encode($general));
        $definition = $general['data']['app']['modelScreen'];
        self::assertSame(['company', 'company_logo', 'copyright_name', 'copyright_year'], $definition['blocks'][0]['fields']);
    }
}
