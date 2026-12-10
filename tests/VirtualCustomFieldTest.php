<?php

namespace Light\Framework\Tests;

use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use Light\Db\Database;
use Light\Framework\App;
use Light\Framework\Auth\Service;
use Light\Framework\Database\Sql;
use Light\Framework\Model\CustomField;
use Light\Framework\Model\User;
use Light\Framework\Tests\Fixtures\VirtualProduct;
use Light\Framework\Tests\Fixtures\VirtualProductController;
use PDO;
use PDOStatement;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TheCodingMachine\GraphQLite\{AggregateControllerQueryProvider, FactoryContext, QueryProviderFactoryInterface, QueryProviderInterface};

final class VirtualCustomFieldTest extends TestCase
{
    private Database $previousDatabase;
    private PDO $pdo;
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDatabase = Database::getDefault();
        $this->pdo = new class(
            'mysql:host=' . $_ENV['DATABASE_HOSTNAME'] . ';port=' . $_ENV['DATABASE_PORT'] . ';dbname=light_test',
            $_ENV['DATABASE_USERNAME'],
            $_ENV['DATABASE_PASSWORD'],
            [PDO::ATTR_EMULATE_PREPARES => false],
        ) extends PDO {
            public array $statements = [];

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                $this->statements[] = $query;
                return parent::prepare($query, $options);
            }
        };
        Database::setDefault(new Database($this->pdo));
        Sql::execute('CREATE TABLE VirtualProduct (
            id INT NOT NULL PRIMARY KEY, name VARCHAR(50), price DECIMAL(30, 4),
            discount INT, stock INT, expiry_date DATE, secret VARCHAR(50), visible TINYINT NOT NULL
        )');

        $user = User::Create(['username' => 'virtual-field-test', 'join_date' => '2026-01-01']);
        $user->save();
        foreach (['add', 'list', 'update', 'delete'] as $action) {
            Sql::insert('Permission', ['user_id' => $user->user_id, 'value' => "custom_field.$action"]);
        }

        $this->configureApp($user);
    }

    private function configureApp(User $user): void
    {
        $this->app = new App();
        $registry = $this->app->getCustomFieldRegistry();
        $registry->register('VirtualProduct', VirtualProduct::class, 'VirtualProduct', 'CreateCustomerInput', 'UpdateCustomerInput');
        $registry->allowExpressionColumns('VirtualProduct', 'name', 'price', 'discount', 'stock', 'expiry_date');
        $this->app->getSchemaFactory()->addQueryProviderFactory(new class implements QueryProviderFactoryInterface {
            public function create(FactoryContext $context): QueryProviderInterface
            {
                $container = new \League\Container\Container();
                $container->add(VirtualProductController::class);
                return new AggregateControllerQueryProvider(
                    [VirtualProductController::class],
                    $context->getFieldsBuilder(),
                    $container,
                );
            }
        });

        $auth = $this->createStub(Service::class);
        $auth->method('isLogged')->willReturn(true);
        $auth->method('isAllowed')->willReturnCallback(fn (string $right) => $user->isGranted($this->app, $right));
        $auth->method('getUser')->willReturn($user);
        $this->app->setAuthServiceFactory(fn () => $auth);
        $this->app->process(new ServerRequest(), new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new EmptyResponse();
            }
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->previousDatabase)) {
            try {
                Sql::execute('DROP TABLE IF EXISTS VirtualProduct');
            } finally {
                Database::setDefault($this->previousDatabase);
            }
        }
        parent::tearDown();
    }

    private function execute(string $query, array $variables = [], bool $debug = true): array
    {
        return $this->app->execute((new ServerRequest())->withParsedBody(compact('query', 'variables')))
            ->toArray($debug ? \GraphQL\Error\DebugFlag::INCLUDE_DEBUG_MESSAGE : 0);
    }

    private function createField(string $name, string $expression, string $output = 'string'): int
    {
        $result = $this->execute(
            'mutation ($data: CreateCustomFieldInput!) { addCustomField(data: $data) }',
            ['data' => ['model' => 'VirtualProduct', 'name' => $name, 'label' => $name, 'virtual' => true,
                'expression' => $expression, 'output_type' => $output, 'filterable' => true, 'sortable' => true]],
        );
        self::assertArrayNotHasKey('errors', $result, json_encode($result));
        return $result['data']['addCustomField'];
    }

    private function insertProducts(): void
    {
        Sql::execute("INSERT INTO VirtualProduct VALUES
            (1, 'One', 200, 25, 2, CURRENT_DATE + INTERVAL 4 DAY, 'hidden', 1),
            (2, 'Two', 100, NULL, 0, CURRENT_DATE, 'hidden', 1),
            (3, 'Three', 500, 0, 2, NULL, 'hidden', 0),
            (4, 'Four', 9007199254740993.1234, 0, 1, NULL, 'hidden', 1)");
    }

    public function testLifecycleSchemaAndReadOnlyHydration(): void
    {
        $this->insertProducts();
        $id = $this->createField('final_price', 'price * (1 - COALESCE(discount, 0) / 100)', 'decimal');
        self::assertNotContains('final_price', array_column(Sql::columns('VirtualProduct'), 'name'));
        self::assertSame([], CustomField::physicalFieldNames('VirtualProduct'));
        $inserted = VirtualProduct::Create(['id' => 5, 'name' => 'Inserted', 'price' => '7.50',
            'discount' => 0, 'visible' => 1, 'final_price' => 0]);
        $inserted->save();
        self::assertNull($inserted->getVirtualValue('final_price'));
        self::assertSame('7.50000000', VirtualProduct::Get(5)->getVirtualValue('final_price'));
        $record = VirtualProduct::Get(1);
        self::assertSame('150.00000000', $record->getVirtualValue('final_price'));
        self::assertFalse($record->isDirty());
        self::assertArrayNotHasKey('final_price', $record->toArray());
        $record->final_price = 0;
        self::assertSame('150.00000000', $record->getVirtualValue('final_price'));
        $record->bind(['name' => 'Updated', 'final_price' => 0])->save();
        self::assertSame('150.00000000', VirtualProduct::Get(1)->getVirtualValue('final_price'));
        self::assertSame('Updated', VirtualProduct::Get(1)->name);
        $audit = Sql::rows('SELECT source, target FROM EventLog WHERE class = ? AND action = ?', [VirtualProduct::class, 'Update'])[0];
        self::assertArrayNotHasKey('final_price', json_decode($audit['source'], true));
        self::assertArrayNotHasKey('final_price', json_decode($audit['target'], true));
        self::assertSame('9007199254740993.12340000', VirtualProduct::Get(4)->getVirtualValue('final_price'));
        self::assertSame(['data' => ['virtualProduct' => ['id' => 1, 'total' => '150.00000000']]], $this->execute(
            '{ virtualProduct(id: 1) { id ...ProductTotal } } fragment ProductTotal on VirtualProduct { total: final_price }'
        ));
        self::assertArrayHasKey('errors', $this->execute('mutation { saveVirtualProduct(data: { final_price: "100" }) }'));
        self::assertArrayHasKey('errors', $this->execute('mutation { editVirtualProduct(data: { final_price: "100" }) }'));
        self::assertArrayHasKey('errors', $this->execute('mutation { addCustomField(data: {
            model: "VirtualProduct", name: "final_price", virtual: true, expression: "price" }) }'));
        self::assertArrayHasKey('errors', $this->execute('mutation { addCustomField(data: {
            model: "VirtualProduct", name: "name", virtual: true, expression: "price" }) }'));
        self::assertArrayHasKey('errors', $this->execute("mutation { updateCustomField(id: $id, data: {virtual: false}) }"));
        self::assertSame(['data' => ['updateCustomField' => true]], $this->execute(
            "mutation { updateCustomField(id: $id, data: {expression: \"ROUND(price, 2)\", output_type: \"float\"}) }"
        ));
        self::assertSame(['data' => ['virtualProduct' => ['final_price' => 200.0]]], $this->execute(
            '{ virtualProduct(id: 1) { final_price } }'
        ));
        self::assertSame(['data' => ['deleteCustomField' => true]], $this->execute("mutation { deleteCustomField(id: $id) }"));
        self::assertArrayHasKey('errors', $this->execute('{ virtualProduct(id: 1) { final_price } }'));
        self::assertSame('Updated', VirtualProduct::Get(1)->name);
    }

    public function testExpressionsFiltersPaginationAndIndependentAliases(): void
    {
        $this->insertProducts();
        $this->createField('final_price', 'price * (1 - COALESCE(discount, 0) / 100)', 'decimal');
        $this->createField('in_stock', 'price >= 100 AND stock > 0', 'boolean');
        $this->createField('description', "CASE WHEN stock > 0 THEN CONCAT(name, ' is in stock') ELSE 'Unavailable' END");
        $this->createField('days_left', 'DATEDIFF(expiry_date, CURRENT_DATE)', 'integer');
        $screen = $this->app->getCustomFieldRegistry()->expandScreen('VirtualProduct', [
            'blocks' => [
                ['type' => 'form', 'fields' => ['name'], 'customFields' => true],
                ['type' => 'view', 'fields' => ['name'], 'customFields' => true],
                ['type' => 'table', 'columns' => ['name'], 'customFields' => true],
            ],
        ]);
        self::assertSame(['name'], $screen['blocks'][0]['fields']);
        self::assertContains('in_stock', $screen['blocks'][1]['fields']);
        self::assertContains('final_price', $screen['blocks'][2]['columns']);
        self::assertTrue($screen['fields']['in_stock']['readonly']);
        self::assertSame('boolean', $screen['fields']['in_stock']['searchType']);
        $result = $this->execute('{
            high: virtualProducts(filters: { final_price: {gte: "150"}, in_stock: true, visible: 1 }, sort: "final_price:desc") {
                meta { total }
                data(limit: 1) { id description in_stock ... on VirtualProduct { days_left } }
            }
            low: virtualProducts(filters: { description: {contains: "Unavailable"}, in_stock: false }, sort: "final_price:asc") {
                data(limit: 1) { id description days_left }
            }
        }');
        self::assertArrayNotHasKey('errors', $result, json_encode($result));
        self::assertSame(['total' => 2], $result['data']['high']['meta']);
        self::assertSame([['id' => 4, 'description' => 'Four is in stock', 'in_stock' => true, 'days_left' => null]], $result['data']['high']['data']);
        self::assertSame([['id' => 2, 'description' => 'Unavailable', 'days_left' => 0]], $result['data']['low']['data']);
        $base = VirtualProduct::Query();
        $page = $base->filters(['final_price' => ['gte' => '150']])->sort('final_price:asc')->offset(1)->limit(1);
        self::assertSame(3, $base->count());
        self::assertSame(2, $page->count());
        self::assertSame(4, $page->first()->id);
        $mixed = $base->limit(1)->offset(1)
            ->where(['_or' => [['id' => 2], ['final_price' => ['gte' => '150']]]])
            ->sort('in_stock:desc,id:desc');
        self::assertSame(3, $mixed->count());
        self::assertSame([1], array_map(static fn (VirtualProduct $row) => $row->id, $mixed->toArray()));
        self::assertSame(1, $mixed->first()->id);
        self::assertSame(3, $base->select('name')->count());
        self::assertSame(0, $base->filters(['final_price' => ['gte' => '9007199254740993.12340001']])->count());
        $cursor = iterator_to_array($base->sort('id:asc')->limit(2)->asReadOnly()->cursor());
        self::assertCount(2, $cursor);
        self::assertTrue($cursor[0]->isReadOnly());
        self::assertSame('One is in stock', $cursor[0]->getVirtualValue('description'));
    }

    public function testRejectsUnsafeSyntaxAndUnavailableSources(): void
    {
        self::assertSame(['data' => ['customFieldExpressionColumns' => ['name', 'price', 'discount', 'stock', 'expiry_date']]], $this->execute(
            '{ customFieldExpressionColumns(model: "VirtualProduct") }'
        ));
        foreach ([
            'secret', 'unknown_column', 'price; SELECT 1', 'price-- 1', 'price /* test */', 'price # test',
            '(SELECT 1)', 'price JOIN User', 'information_schema.tables', 'SLEEP(10)', 'BENCHMARK(10, 1)',
            'LOAD_FILE(name)', '@price', 'ROUND(price, 2, 3)', 'price IS TRUE', 'CALL custom_function()',
            str_repeat('(', 21) . 'price' . str_repeat(')', 21), str_repeat('1+', 100) . '1', str_repeat(' ', 4097),
        ] as $expression) {
            $result = $this->execute('query ($expression: String!) {
                validateCustomFieldExpression(model: "VirtualProduct", expression: $expression, output_type: "string")
            }', compact('expression'), false);
            self::assertSame('Invalid expression or unavailable column reference.', $result['errors'][0]['message'], $expression);
        }
        $this->createField('days_left', 'DATEDIFF(expiry_date, CURRENT_DATE)', 'integer');
        Sql::execute('ALTER TABLE VirtualProduct DROP COLUMN expiry_date');
        Database::getDefault()->clearMetadata();
        self::assertArrayHasKey('errors', $this->execute('{ virtualProduct(id: 1) { days_left } }', debug: false));
        self::assertSame(['data' => ['virtualProduct' => null]], $this->execute('{ virtualProduct(id: 1) { id } }'));
    }

    public function testProductionErrorsHideDatabaseDetails(): void
    {
        $this->insertProducts();
        $large = str_repeat('9', 65);
        $this->createField('overflow', "$large * $large", 'decimal');
        Sql::insert('Config', ['name' => 'mode', 'value' => 'prod']);
        $user = User::Get(['username' => 'virtual-field-test']);
        $this->configureApp($user);
        self::assertFalse($this->app->isDevMode());
        $result = $this->execute('{ virtualProduct(id: 1) { overflow } }', debug: false);
        self::assertSame('Internal server error', $result['errors'][0]['message']);
        self::assertNull($result['data']['virtualProduct']);
    }

    public function testOneSetBasedDataQueryForOneHundredRows(): void
    {
        $this->createField('total', 'price * COALESCE(stock, 0)', 'decimal');
        $insert = $this->pdo->prepare('INSERT INTO VirtualProduct (id, price, stock, visible) VALUES (?, 12.34, 2, 1)');
        for ($id = 1; $id <= 100; $id++) {
            $insert->execute([$id]);
        }
        $this->pdo->statements = [];
        $result = $this->execute('{ virtualProducts(filters: {total: {gte: "20"}}, sort: "total:desc") {
            data(limit: 100) { id total }
            meta { total }
        } }');
        self::assertArrayNotHasKey('errors', $result, json_encode($result));
        self::assertCount(100, $result['data']['virtualProducts']['data']);
        self::assertSame(100, $result['data']['virtualProducts']['meta']['total']);
        $sql = $this->pdo->statements;
        $data = array_values(array_filter($sql, static fn (string $query) => str_contains($query, 'AS `total`')));
        $count = array_values(array_filter($sql, static fn (string $query) => str_contains($query, 'COUNT(*)') && str_contains($query, 'FROM `VirtualProduct`')));
        $definitions = array_filter($sql, static fn (string $query) => str_contains($query, 'FROM `CustomField`'));
        $columns = array_filter($sql, static fn (string $query) => str_contains($query, 'information_schema.COLUMNS'));
        self::assertCount(1, $data, implode("\n", $sql));
        self::assertCount(1, $count, implode("\n", $sql));
        self::assertCount(1, $definitions, implode("\n", $sql));
        self::assertCount(1, $columns, implode("\n", $sql));
        self::assertStringContainsString('WHERE', $data[0]);
        self::assertStringContainsString('ORDER BY', $data[0]);
        self::assertStringContainsString('COALESCE', $count[0]);
        self::assertStringNotContainsString('AS `total`', $count[0]);
        $this->pdo->statements = [];
        $result = $this->execute('{ virtualProducts { data(limit: 1) { id } } }');
        self::assertArrayNotHasKey('errors', $result, json_encode($result));
        self::assertCount(0, array_filter($this->pdo->statements, static fn (string $query) => str_contains($query, 'COUNT(*)')));
        if (getenv('LIGHT_TEST_PRINT_VIRTUAL_SQL')) {
            fwrite(STDERR, "\nMetadata queries: " . count($definitions) . " definitions, " . count($columns) . " column lookups\nData: {$data[0]}\nCount: {$count[0]}\n");
        }
    }
}
