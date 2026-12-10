<?php

declare(strict_types=1);

namespace Light\Framework\Tests;

use Laminas\Diactoros\ServerRequest;
use Light\Framework\App;
use Light\Framework\Auth\Service;
use Light\Framework\Database\Sql;
use Light\Framework\Model\User;

final class DatabaseModelSchemaTest extends TestCase
{
    public function testPublishedProductAppearsInGraphQLWithPaginationAndPermissions(): void
    {
        Sql::execute('CREATE TABLE Product (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100), cost INT, secret VARCHAR(100), description TEXT, status INT NULL DEFAULT 0, category_id INT NULL)');
        try {
            Sql::execute('CREATE TABLE ModelDefinition (
                model_definition_id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(64) UNIQUE, table_name VARCHAR(64), primary_key_column VARCHAR(64),
                status VARCHAR(16), list_enabled TINYINT, list_permission VARCHAR(128),
                read_enabled TINYINT NOT NULL DEFAULT 0, read_permission VARCHAR(128),
                create_enabled TINYINT NOT NULL DEFAULT 0, create_permission VARCHAR(128),
                update_enabled TINYINT NOT NULL DEFAULT 0, update_permission VARCHAR(128),
                delete_enabled TINYINT NOT NULL DEFAULT 0, delete_permission VARCHAR(128)
            )');
            Sql::execute('CREATE TABLE ModelFieldDefinition (
                model_field_definition_id INT AUTO_INCREMENT PRIMARY KEY, model_definition_id INT, field_name VARCHAR(64),
                readable TINYINT, read_permission VARCHAR(128), label VARCHAR(128), form_config JSON NULL, writable TINYINT NOT NULL DEFAULT 0, write_permission VARCHAR(128), UNIQUE (model_definition_id, field_name)
            )');
            Sql::execute("INSERT INTO Product (id, name, cost, secret) VALUES (1, 'One', 50, 'private'), (2, 'Two', 60, 'private')");
            Sql::execute("INSERT INTO ModelDefinition (model_definition_id, name, table_name, primary_key_column, status, list_enabled, list_permission) VALUES (1, 'Product', 'Product', 'id', 'published', 1, 'product.list')");
            Sql::execute("INSERT INTO ModelFieldDefinition (model_field_definition_id, model_definition_id, field_name, readable, read_permission) VALUES
                (1, 1, 'id', 1, NULL), (2, 1, 'name', 1, NULL), (3, 1, 'secret', 0, NULL),
                (4, 1, 'cost', 1, 'product.cost'), (5, 1, 'missing', 1, NULL)");

            $user = User::Create(['username' => 'product-screen-test', 'join_date' => '2026-01-01']);
            $user->save();
            Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'product.list']);
            Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'product.create']);
            $app = new App();
            $allowed = $this->createStub(Service::class);
            $allowed->method('isAllowed')->willReturnCallback(static fn (string $right): bool => $right === 'product.list');
            $app->setAuthServiceFactory(static fn () => $allowed);

            $run = static fn (string $query): array => $app->execute(
                (new ServerRequest())->withParsedBody(['query' => $query])
            )->toArray(\GraphQL\Error\DebugFlag::INCLUDE_DEBUG_MESSAGE);

            self::assertSame(['data' => ['products' => ['data' => [['id' => '1'], ['id' => '2']]]]],
                $run('{ products { data { id } } }'));
            self::assertSame(['data' => ['products' => ['data' => [['id' => '2', 'name' => 'Two']], 'meta' => ['total' => 2]]]],
                $run('{ products { data(limit: 1, offset: 1) { id name } meta { total } } }'));
            self::assertArrayHasKey('errors', $run('{ products { data { secret missing } } }'));
            self::assertSame('Access denied.', $run('{ products { data(limit: 1) { cost } } }')['errors'][0]['message']);

            $denied = $this->createStub(Service::class);
            $denied->method('isAllowed')->willReturn(false);
            $app->setAuthServiceFactory(static fn () => $denied);
            self::assertSame('Access denied.', $run('{ products { data { id } } }')['errors'][0]['message']);

            Sql::execute("UPDATE ModelDefinition SET status = 'draft'");
            self::assertArrayHasKey('errors', $run('{ products { data { id } } }'));

            $manager = $this->createStub(Service::class);
            $manager->method('isLogged')->willReturn(true);
            $manager->method('getUser')->willReturn($user);
            $categoryAllowed = false;
            $manageAllowed = false;
            $manager->method('isAllowed')->willReturnCallback(static function (string $right) use (&$categoryAllowed, &$manageAllowed): bool {
                return $right === 'product.list' || ($right === 'model_definition.manage' && $manageAllowed)
                    || ($right === 'category.list' && $categoryAllowed);
            });
            $app->setAuthServiceFactory(static fn () => $manager);
            $app->process(new ServerRequest(), new class implements \Psr\Http\Server\RequestHandlerInterface {
                public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
                {
                    return new \Laminas\Diactoros\Response\EmptyResponse();
                }
            });
            self::assertArrayHasKey('errors', $run(
                'mutation { addModelDefinitionColumn(id: 1, name: "unauthorized", type: "text") }'
            ));
            self::assertNotContains('unauthorized', array_column(Sql::columns('Product'), 'name'));

            $manageAllowed = true;
            $list = $run('{ modelDefinitions modelDefinitionTables modelDefinitionColumns(table: "Product") }');
            self::assertArrayNotHasKey('errors', $list, json_encode($list));
            self::assertContains('Product', $list['data']['modelDefinitionTables']);
            self::assertSame('draft', $list['data']['modelDefinitions'][0]['status']);
            $publish = $run('mutation {
                saveModelDefinition(id: 1, name: "Product", table: "Product", status: "published",
                    listEnabled: true, listPermission: "product.list", readEnabled: true, readPermission: "product.view", createEnabled: true, createPermission: "product.create",
                    updateEnabled: true, updatePermission: "product.update", deleteEnabled: true, deletePermission: "product.delete",
                    fields: [{field_name: "id", readable: true}, {field_name: "name", readable: true, writable: true},
                        {field_name: "description", readable: false, writable: true}])
            }');
            self::assertSame(['data' => ['saveModelDefinition' => 1]], $publish);
            self::assertArrayNotHasKey('errors', $run('{ products { data { id } } }'));
            $screenQuery = '{ app { resolveScreenRoute(path: "/Product") } }';
            $response = $run($screenQuery);
            self::assertArrayNotHasKey('errors', $response, json_encode($response));
            $screen = $response['data']['app']['resolveScreenRoute'];
            self::assertSame(['kind' => 'collection', 'path' => ['products'], 'databaseModel' => 'Product'], $screen['dataSource']);
            self::assertSame(['id', 'name'], $screen['screen']['blocks'][0]['columns']);
            self::assertSame('id', $screen['screen']['idField']);
            $viewRecord = '{ databaseModelRecord(model: "Product", id: "1") }';
            self::assertNull($run($viewRecord)['data']['databaseModelRecord']);
            Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'product.view']);
            Sql::execute("UPDATE ModelFieldDefinition SET label = 'Product name' WHERE field_name = 'name'");
            $view = $run($viewRecord);
            self::assertArrayNotHasKey('errors', $view, json_encode($view));
            self::assertSame(['id' => 1, 'name' => 'One'], $view['data']['databaseModelRecord']['record']);
            self::assertSame(['id' => ['label' => 'ID'], 'name' => ['label' => 'Product name']],
                $view['data']['databaseModelRecord']['fields']);
            self::assertNull($run('{ databaseModelRecord(model: "Product", id: "999") }')['data']['databaseModelRecord']);
            self::assertSame('/Product/add', $screen['createPath']);
            $form = $run('{ modelCreationForm(model: "Product") }');
            self::assertArrayNotHasKey('errors', $form, json_encode($form));
            self::assertSame(['name' => 'text', 'description' => 'textarea'],
                array_column($form['data']['modelCreationForm'], 'type', 'name'));
            self::assertSame(['data' => ['createDatabaseModelRecord' => true]], $run(
                'mutation { createDatabaseModelRecord(model: "Product", data: {name: "New Product"}) }'
            ));
            self::assertArrayHasKey('errors', $run(
                'mutation { createDatabaseModelRecord(model: "Product", data: {name: "No", secret: "No"}) }'
            ));
            self::assertSame('New Product', Sql::rows('SELECT name FROM Product WHERE id = 3')[0]['name']);
            $edit = '{ modelUpdateForm(model: "Product", id: "3") }';
            $update = 'mutation { updateDatabaseModelRecord(model: "Product", id: "3", data: {name: "Renamed", description: "Line one\nLine two"}) }';
            $removeRecord = 'mutation { deleteDatabaseModelRecord(model: "Product", id: "3") }';
            self::assertNull($run($edit)['data']['modelUpdateForm']);
            self::assertArrayHasKey('errors', $run($update));
            self::assertArrayHasKey('errors', $run($removeRecord));
            foreach (['product.update', 'product.delete'] as $right) {
                Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => $right]);
            }
            self::assertSame(['view', 'edit', 'delete'], $run($screenQuery)['data']['app']['resolveScreenRoute']['screen']['blocks'][0]['actions']);
            $editForm = $run($edit)['data']['modelUpdateForm'];
            self::assertSame(['name' => 'New Product'], $editForm['values']);
            self::assertSame(['name' => 'text', 'description' => 'textarea'],
                array_column($editForm['fields'], 'type', 'name'));
            self::assertArrayHasKey('errors', $run(
                'mutation { updateDatabaseModelRecord(model: "Product", id: "3", data: {id: 4}) }'
            ));
            self::assertSame(['data' => ['updateDatabaseModelRecord' => true]], $run($update));
            self::assertSame(['name' => 'Renamed', 'description' => "Line one\nLine two"],
                Sql::rows('SELECT name, description FROM Product WHERE id = 3')[0]);
            self::assertArrayHasKey('errors', $run(
                'mutation { deleteDatabaseModelRecord(model: "Product", id: "3junk") }'
            ));
            self::assertSame(['data' => ['deleteDatabaseModelRecord' => true]], $run($removeRecord));
            self::assertSame(['data' => ['deleteDatabaseModelRecord' => false]], $run($removeRecord));
            self::assertCount(2, Sql::rows('SELECT id FROM Product'));
            Sql::execute("UPDATE ModelFieldDefinition SET readable = 0 WHERE field_name = 'id'");
            self::assertSame('__light_row_key', $run($screenQuery)['data']['app']['resolveScreenRoute']['screen']['idField']);
            Sql::execute("DELETE FROM Permission WHERE user_id = ? AND value = ?", [$user->user_id, 'product.list']);
            self::assertNull($run($screenQuery)['data']['app']['resolveScreenRoute']);
            self::assertSame(['name' => 'One'], $run($viewRecord)['data']['databaseModelRecord']['record']);
            $register = $run('mutation {
                saveModelDefinition(name: "ProductArchive", table: "Product", status: "draft",
                    listEnabled: false, listPermission: "", fields: [{field_name: "id", readable: true}])
            }');
            self::assertSame(['data' => ['saveModelDefinition' => 2]], $register);

            $configureStatus = $run('mutation {
                saveModelDefinition(id: 1, name: "Product", table: "Product", status: "published",
                    listEnabled: true, listPermission: "product.list",
                    fields: [{field_name: "status", readable: true, writable: true,
                        form_config: """{"input":"select","required":true,"options":[{"value":0,"label":"Active"},{"value":1,"label":"Inactive"}]}"""}])
            }');
            self::assertSame(['data' => ['saveModelDefinition' => 1]], $configureStatus);
            $form = $run('{ modelCreationForm(model: "Product") }');
            $status = array_column($form['data']['modelCreationForm'], null, 'name')['status'];
            self::assertSame('select', $status['input']);
            self::assertTrue($status['required']);
            self::assertSame(['0', '1'], array_column($status['options'], 'value'));
            self::assertArrayHasKey('errors', $run('mutation {
                createDatabaseModelRecord(model: "Product", data: {name: "Missing status"})
            }'));
            self::assertArrayHasKey('errors', $run('mutation {
                updateDatabaseModelRecord(model: "Product", id: "1", data: {status: 2})
            }'));
            self::assertSame(['data' => ['updateDatabaseModelRecord' => true]], $run('mutation {
                updateDatabaseModelRecord(model: "Product", id: "1", data: {status: "0"})
            }'));
            $view = $run($viewRecord)['data']['databaseModelRecord'];
            self::assertSame(0, $view['record']['status']);
            self::assertSame('Active', $view['fields']['status']['valueOptions'][0]['label']);
            Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'product.list']);
            $screen = $run($screenQuery)['data']['app']['resolveScreenRoute']['screen'];
            self::assertSame('Inactive', $screen['fields']['status']['valueOptions'][1]['label']);

            Sql::execute('CREATE TABLE Category (id INT PRIMARY KEY, name VARCHAR(100) NOT NULL)');
            Sql::execute("INSERT INTO Category VALUES (1, 'Drinks'), (2, 'Snacks')");
            Sql::execute("INSERT INTO ModelDefinition (model_definition_id, name, table_name, primary_key_column, status, list_enabled, list_permission)
                VALUES (3, 'Category', 'Category', 'id', 'published', 1, 'category.list')");
            Sql::execute("INSERT INTO ModelFieldDefinition (model_definition_id, field_name, readable)
                VALUES (3, 'id', 1), (3, 'name', 1)");
            $relation = $run('mutation {
                saveModelDefinition(id: 1, name: "Product", table: "Product", status: "published",
                    listEnabled: true, listPermission: "product.list",
                    fields: [{field_name: "category_id", readable: true, writable: true,
                        form_config: """{"input":"relation","relation":{"model":"Category","label":"name"}}"""}])
            }');
            self::assertSame(['data' => ['saveModelDefinition' => 1]], $relation);
            $creation = '{ modelCreationForm(model: "Product") }';
            $updateCategory = 'mutation { updateDatabaseModelRecord(model: "Product", id: "1", data: {category_id: "2"}) }';
            self::assertArrayNotHasKey('category_id', array_column($run($creation)['data']['modelCreationForm'], null, 'name'));
            self::assertArrayHasKey('errors', $run($updateCategory));
            $categoryQuery = '{ products { data { category_id category { name } } } }';
            self::assertSame('Access denied.', $run($categoryQuery)['errors'][0]['message']);
            self::assertArrayNotHasKey('category', $run($screenQuery)['data']['app']['resolveScreenRoute']['screen']['fields']);
            Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => 'category.list']);
            $categoryAllowed = true;
            $category = array_column($run($creation)['data']['modelCreationForm'], null, 'name')['category_id'];
            self::assertSame('select', $category['input']);
            self::assertSame([['value' => '1', 'label' => 'Drinks'], ['value' => '2', 'label' => 'Snacks']], $category['options']);
            self::assertSame(['data' => ['updateDatabaseModelRecord' => true]], $run($updateCategory));
            self::assertSame(2, Sql::rows('SELECT category_id FROM Product WHERE id = 1')[0]['category_id']);
            self::assertSame([
                ['category_id' => 2, 'category' => ['name' => 'Snacks']],
                ['category_id' => null, 'category' => null],
            ], $run($categoryQuery)['data']['products']['data']);
            $screen = $run($screenQuery)['data']['app']['resolveScreenRoute']['screen'];
            self::assertSame('name', $screen['fields']['category']['relationLabel']);
            self::assertContains('category', $screen['blocks'][0]['columns']);
            self::assertArrayHasKey('errors', $run(str_replace('"2"', '"99"', $updateCategory)));
            Sql::execute("UPDATE ModelFieldDefinition SET read_permission = 'category.private' WHERE model_definition_id = 3 AND field_name = 'name'");
            self::assertArrayHasKey('errors', $run($updateCategory));
            self::assertSame('Access denied.', $run($categoryQuery)['errors'][0]['message']);
            self::assertArrayNotHasKey('category', $run($screenQuery)['data']['app']['resolveScreenRoute']['screen']['fields']);
            self::assertArrayNotHasKey('category_id', array_column($run($creation)['data']['modelCreationForm'], null, 'name'));

            $this->assertAddingPhysicalColumns($run);

            $delete = 'mutation { deleteModelDefinition(id: 1) }';
            self::assertSame(['data' => ['deleteModelDefinition' => true]], $run($delete));
            self::assertSame(['data' => ['deleteModelDefinition' => false]], $run($delete));
            self::assertSame([], Sql::rows('SELECT field_name FROM ModelFieldDefinition WHERE model_definition_id = 1'));
            self::assertSame('ProductArchive', Sql::rows('SELECT name FROM ModelDefinition WHERE model_definition_id = 2')[0]['name']);
            self::assertCount(2, Sql::rows('SELECT id FROM Product'));
            self::assertArrayHasKey('errors', $run('{ products { data { name } } }'));
            if (method_exists(\Light\Db\Query::class, 'withVirtualField')) {
                $this->assertExistingModelVirtualFields($app, $user, $run);
            }
        } finally {
            Sql::execute('DROP TABLE IF EXISTS ModelFieldDefinition, ModelDefinition, Product, Category');
        }
    }
    private function assertAddingPhysicalColumns(callable $run): void
    {
        $add = 'mutation { addModelDefinitionColumn(id: 1, name: "notes", type: "varchar") }';
        Sql::execute("CREATE TRIGGER reject_product_notes BEFORE INSERT ON ModelFieldDefinition FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Test field settings write failure'");
        try {
            self::assertArrayHasKey('errors', $run($add));
            $column = array_column(Sql::columns('Product'), null, 'name')['notes'];
            self::assertSame('varchar(255)', $column['declaration']);
            self::assertSame(1, (int) $column['nullable']);
            self::assertSame([], Sql::rows("SELECT field_name FROM ModelFieldDefinition WHERE field_name = 'notes'"));
        } finally {
            Sql::execute('DROP TRIGGER reject_product_notes');
        }

        self::assertSame(['data' => ['addModelDefinitionColumn' => true]], $run($add));
        self::assertArrayHasKey('errors', $run(str_replace('"varchar"', '"text"', $add)));
        self::assertArrayHasKey('errors', $run(str_replace('"notes"', '"id"', $add)));
        self::assertArrayHasKey('errors', $run(str_replace('"varchar"', '"varchar(999)"', $add)));
        self::assertSame(['readable' => 0, 'writable' => 0], Sql::rows(
            "SELECT readable, writable FROM ModelFieldDefinition WHERE model_definition_id = 1 AND field_name = 'notes'"
        )[0]);

        $configure = $run('mutation {
            saveModelDefinition(id: 1, name: "Product", table: "Product", status: "published",
                listEnabled: true, listPermission: "product.list",
                fields: [{field_name: "notes", readable: true, writable: true}])
        }');
        self::assertSame(['data' => ['saveModelDefinition' => 1]], $configure);
        self::assertSame(['data' => ['addModelDefinitionColumn' => true]], $run($add));
        self::assertSame(['data' => ['updateDatabaseModelRecord' => true]], $run('mutation {
            updateDatabaseModelRecord(model: "Product", id: "1", data: {notes: "Published"})
        }'));
        self::assertSame('Published', $run('{ products { data(limit: 1) { notes } } }')['data']['products']['data'][0]['notes']);
    }

    private function assertExistingModelVirtualFields(App $app, User $user, callable $run): void
    {
        $manager = $this->createStub(Service::class);
        $manager->method('isLogged')->willReturn(true);
        $manager->method('getUser')->willReturn($user);
        $allowVirtual = false;
        $manager->method('isAllowed')->willReturnCallback(static function (string $right) use (&$allowVirtual): bool {
            return in_array($right, ['model_definition.manage', 'user.list'], true)
                || ($allowVirtual && $right === 'user.display_name');
        });
        $app->setAuthServiceFactory(static fn () => $manager);
        $app->process(new ServerRequest(), new class implements \Psr\Http\Server\RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                return new \Laminas\Diactoros\Response\EmptyResponse();
            }
        });
        $user->first_name = 'Test';
        $user->last_name = 'Person';
        $user->save();

        $save = <<<'GQL'
            mutation {
                saveModelDefinition(name: "User", table: "User", status: "published",
                    listEnabled: true, listPermission: "user.list",
                    updateEnabled: true, updatePermission: "user.update",
                    fields: [
                        {field_name: "name", readable: true,
                            form_config: """{"input":"virtual","expression":"username","output_type":"string"}"""},
                        {field_name: "display_name", readable: true, read_permission: "user.display_name",
                            form_config: """{"input":"virtual","expression":"username","output_type":"string"}"""}
                    ])
            }
            GQL;
        $result = $run($save);
        self::assertArrayNotHasKey('errors', $result, json_encode($result));
        $id = $result['data']['saveModelDefinition'];
        $definition = Sql::rows('SELECT list_enabled, update_enabled FROM ModelDefinition WHERE model_definition_id = ?', [$id])[0];
        self::assertSame(['list_enabled' => 0, 'update_enabled' => 0], $definition);

        $query = '{ app { users { data { name display_name } } } }';
        self::assertSame('Access denied.', $run($query)['errors'][0]['message']);
        $allowVirtual = true;
        self::assertSame(
            [['name' => 'Test Person', 'display_name' => $user->username]],
            $run($query)['data']['app']['users']['data'] ?? null,
        );
        self::assertNull(User::Get($user->user_id)->getVirtualValue('name'));
        self::assertSame(['data' => ['deleteModelDefinition' => true]], $run("mutation { deleteModelDefinition(id: $id) }"));
        self::assertSame([], Sql::rows('SELECT field_name FROM ModelFieldDefinition WHERE model_definition_id = ?', [$id]));
        $deleted = $run($query);
        self::assertArrayHasKey('errors', $deleted, json_encode($deleted));
    }
}
