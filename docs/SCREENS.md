# Backend-defined screens

A `ScreenProvider` defines field metadata and a layout for a model and mode. Nuxt Light can render it in a custom page or through a managed route.

## Define and register a provider

Create a provider for your screen and return `null` for modes it does not handle. This example uses the framework's GraphQL `system` query.

```php
<?php

use Light\Framework\Screen\ScreenProvider;

final class ServerOverviewScreens implements ScreenProvider
{
    public function model(): string
    {
        return 'ServerOverview';
    }

    public function screen(string $mode): ?array
    {
        if ($mode !== 'view') {
            return null;
        }

        return [
            'permission' => 'system.index',
            'fields' => [
                'hostname' => ['label' => 'Hostname'],
                'os' => ['label' => 'Operating system'],
            ],
            'blocks' => [
                [
                    'type' => 'card',
                    'title' => 'Server',
                    'minimizable' => true,
                    'blocks' => [
                        ['type' => 'view', 'fields' => ['hostname', 'os']],
                    ],
                ],
            ],
        ];
    }
}
```

Register the provider during app startup or in your extension's `register()` method.

```php
$screens = $app->getScreenRegistry();
$screens->register(new ServerOverviewScreens());
```

The registry supplies `schemaVersion` 1. Put `blocks` at the top level alongside the optional `fields` map and `idField`. Key shared field metadata by GraphQL field name and reference those keys in a block's `fields` or `columns` list. Use the outer `idField` for a shared row key or for the record ID used by related tables.

The client can fetch the definition with `app.modelScreen(model: "ServerOverview", mode: "view")`. A custom Nuxt page can call `useScreenLayout('ServerOverview', 'view')` and pass the returned blocks and fields, plus its data record, to `LScreenLayout`.

## Register a managed route

Register the route after the provider. Use the same prefix in PHP and in Nuxt's `light.managedRoutePrefixes` option.

```php
$screens->registerRoutePrefix('/Reports');
$screens->registerRoute(
    '/Reports/server-overview',
    'Server overview',
    'ServerOverview',
    'view',
    ['kind' => 'record', 'path' => ['system']],
    'system.index',
);
```

`path` follows GraphQL fields from the query root. The example loads a single record from `system`. For a collection, use `kind => 'collection'` and a list field that returns `data` and `meta`. Each collection table needs column names and an `idField` on the table or the outer schema.

The route registry checks the route permission, then the provider's screen permission. The GraphQL data query enforces its own access rules. If you add the route to a menu, use the same URL and route permission.

## Layout blocks

| Type | Settings |
| --- | --- |
| `card` | `blocks` contains child layout blocks. `title` is optional. Set `minimizable` to `true` to show a button that collapses and expands the card. |
| `view` | `fields` lists read-only fields from the record. |
| `form` | `fields`, with optional `layout` (`stack` or `two-column`), `groups`, and `submitMode` (`all`). Use a custom Nuxt page to supply the form route and any dynamic options or validation. |
| `columns` | `items` contains columns with an `md` width and child `blocks`. |
| `tabs` | `items` contains tabs with `id`, `label`, and child `blocks`. `icon` and `permission` are optional. Set `routeQuery` on the block to store the active tab ID in that URL query parameter. |
| `table` | `columns` lists field names. `filters` sets fixed filters, and `name` saves table settings separately. `sortBy` and `actions` are optional. Use `model` for model-based loading. A managed collection uses its route data source. |
| `table` from a record | `source` names an array on the record. Each entry in `columns` defines its own `name`, `label`, and other column metadata. |
| Related `table` | `model`, `mode`, and `filterField` load rows filtered by the current record ID. |

### Per-table field metadata

For a table with named columns, define `fields` on the block to give the table its own labels, search settings, and display formats.

```php
[
    'type' => 'table',
    'model' => 'EventLog',
    'idField' => 'eventlog_id',
    'columns' => ['created_time', 'action'],
    'fields' => [
        'created_time' => ['label' => 'Event time', 'sortable' => true],
        'action' => ['label' => 'Action'],
    ],
]
```

Each local definition replaces the shared definition for that column. Columns without a local definition use the outer `fields` map. Omit the outer map if all tables define their metadata locally and no other blocks need shared fields.

Set `idField` on a table with named columns to use its own row key, such as `eventlog_id` for an Event Log table and `userlog_id` for a User Log table. Tables without a local `idField` use the outer value.
