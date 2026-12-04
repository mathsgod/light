# Virtual CustomFields

A Virtual CustomField stores a same-row SQL expression in `CustomField`. Light reads its result from the same SELECT that loads the model. Virtual values are nullable, are kept separately from mapped attributes, and are excluded from mutation inputs, serialization, dirty tracking and audit snapshots.

## Install or upgrade

1. Install the light-db 2.4 implementation in the companion repository. In a local monorepo checkout, use the sibling package as a Composer path repository. For an existing app, update `mathsgod/light-db` to 2.4 after that package is released. The published 2.3 package lacks the projection and parser APIs. The framework's current lock remains installable for apps using physical CustomFields.
2. Apply [the migration](../migrations/20261204_virtual_custom_fields.sql) to existing MySQL 8.0 installations. Fresh installs get the columns from `db.json`. The migration defaults existing definitions to physical fields and preserves their data.
3. Register the GraphQL model as usual and explicitly approve expression source columns in its extension.

```php
$registry = $app->getCustomFieldRegistry();
$registry->register('Product', Product::class, 'Product', 'CreateProductInput', 'UpdateProductInput');
$registry->allowExpressionColumns('Product', 'price', 'discount', 'quantity', 'stock', 'expiry_date');
```

For local testing from the framework directory in the monorepo, Composer can use the sibling development branch while satisfying the mapper's stable dependency constraint.

```sh
composer config repositories.light-db path ../light-db
composer require 'mathsgod/light-db:dev-main as 2.4.0'
```

Use the existing registration if the model is already registered. Only approve raw physical values that every caller of the model's query is already allowed to read. This includes callers who can filter or sort without requesting the computed output. Omit secrets, hidden columns, role-restricted values and fields whose GraphQL resolver masks the database value. The framework has no default approved column lists.

The tested stack pairs the light-db changes with `light-entity` 1.4, `light-linq` 1.3 or later in the 1.x series, `light-db-graphqlite-mappers` 2.x and GraphQLite 8.3 or later in the 8.x series. Those packages use their existing APIs. Use the companion Nuxt Light changes for the management form.

## Define and query a field

In the Custom Field form, choose **Virtual field**, enter the expression, and select its output type. **Show available columns** lists approved references for the selected model. **Validate expression** checks syntax, allowed references and output type without evaluating records. The metadata mutation performs the same validation when saving. Filtering and sorting each require their own checkbox.

```graphql
mutation {
  addCustomField(data: {
    model: "Product"
    name: "final_price"
    label: "Final price"
    virtual: true
    expression: "price * (1 - COALESCE(discount, 0) / 100)"
    output_type: "decimal"
    filterable: true
    sortable: true
  })
}
```

```graphql
query {
  products(filters: { final_price: { gte: "100.00" } }, sort: "final_price:desc") {
    data(limit: 25, offset: 0) { id name final_price }
    meta { total }
  }
}
```

Use strings for exact decimal filter values and decimal arithmetic in the expression. GraphQL uses String for `decimal` and `string`, Int for `integer`, Float for `float` and Boolean for `boolean`. MySQL decimal values are serialized as strings, preserving the database's precision and scale. SQL arithmetic involving approximate column types can still produce approximate results. Choose an expression whose result fits the declared GraphQL type. SQL NULL returns GraphQL null.

```php
$products = Product::Query()
    ->filters(['final_price' => ['gte' => '100.00']])
    ->sort('final_price:desc')
    ->limit(25);

$total = $products->count();
foreach ($products as $product) {
    echo $product->getVirtualValue('final_price');
}

$product = Product::Get($id);
$price = $product?->getVirtualValue('final_price');
```

Use the normal model query path in nested and single-record resolvers. Objects produced by `Create()` or custom hydration have no computed snapshot. Reload through the normal query path when a new snapshot is required after an insert or update.

## Expression syntax

| Feature | Examples |
| --- | --- |
| Arithmetic | `price * quantity`, `revenue - cost`, unary `+` and `-`, `*`, `/`, `%` |
| Comparison | `=`, `!=`, `<>`, `<`, `<=`, `>`, `>=`, `IS NULL`, `IS NOT NULL` |
| Logic | `NOT`, `AND`, `OR` and parentheses |
| Conditional | `CASE WHEN stock > 0 THEN 'In stock' ELSE 'Out of stock' END` |
| Functions | `ROUND(price, 2)`, `COALESCE(discount, 0)`, `CONCAT(first_name, ' ', last_name)`, `DATEDIFF(expiry_date, CURRENT_DATE)` |
| Literals | Decimal and integer literals, single-quoted strings with doubled quotes, `TRUE`, `FALSE`, `NULL`, `CURRENT_DATE` |

Column references use exact names from the allowlist. SQL keywords and approved function names are case-insensitive. Definitions are limited to 4096 bytes, 160 tokens and 20 recursive parse levels. Light parses the entire expression, quotes column names from metadata and binds literal parameters. SQL comments, statement separators, qualifiers, joins, nested SQL queries, stored procedures, user variables, unapproved functions and references to other virtual fields are outside the grammar. `CURRENT_DATE` uses the database session's date.

## Query execution and schema changes

The registry caches validated definitions within a GraphQL execution and clears them on metadata changes. New executions build a fresh schema and check current physical column references. Definitions with unavailable sources are omitted. Clear the ORM metadata cache after out-of-band physical schema changes in long-running processes and reissue any previously constructed Query objects.

Queries on enabled models project the valid virtual fields as a set. This includes list pages, aliases, fragments, nested queries and `Get()` regardless of the GraphQL selection. Filtering expands the expression into WHERE. Sorting uses the expression in ORDER BY, with independent bound parameters for each occurrence. Counts apply filters without projecting virtual fields, and GraphQL only requests a count when its existing metadata resolver runs. Global query filters, controller authorization and normal model access rules still apply.

Complex expressions can add database work even when clients omit them from GraphQL. A database evaluation failure, such as an arithmetic overflow, fails the record query and is masked by production GraphQL error handling. Filters or sorts over expressions can also require scans or sorts that regular column indexes cannot accelerate. Phase 1 supports same-row scalar expressions. Relationship expressions, aggregation and record previews are outside its scope.

Opt eligible view and model-backed table blocks into virtual fields with `'customFields' => true`. Form blocks keep their existing physical custom-field behavior. Deleting a virtual definition deletes its metadata. Existing physical field creation, edits and column retention on deletion continue to work. Changing the kind of an existing definition requires creating a separate definition.

### Measured MySQL execution

The integration test loaded 100 records with `total = price * COALESCE(stock, 0)`, a decimal filter, a descending sort and `meta.total`. PDO recorded one data SELECT, one count SELECT, one definition lookup and one column lookup. Another request omitted `meta` and issued zero count SELECTs.

The generated SQL below is line-wrapped. Each statement binds its own parameters.

```sql
SELECT `id` AS `id`, `name` AS `name`, `price` AS `price`, `discount` AS `discount`,
       `stock` AS `stock`, `expiry_date` AS `expiry_date`, `secret` AS `secret`, `visible` AS `visible`,
       ((`price` * COALESCE(`stock`, CAST(:p0 AS DECIMAL(1, 0))))) AS `total`
FROM `VirtualProduct`
WHERE (`visible` = :p1)
  AND (((`price` * COALESCE(`stock`, CAST(:p2 AS DECIMAL(1, 0)))))
       >= (CAST(:p3 AS DECIMAL(2, 0))))
ORDER BY ((`price` * COALESCE(`stock`, CAST(:p4 AS DECIMAL(1, 0))))) DESC
LIMIT 100;

SELECT COUNT(*) AS `__linq_count`
FROM (SELECT * FROM `VirtualProduct`
      WHERE (`visible` = :p0)
        AND (((`price` * COALESCE(`stock`, CAST(:p1 AS DECIMAL(1, 0)))))
             >= (CAST(:p2 AS DECIMAL(2, 0))))) AS `__linq_source`;
```
