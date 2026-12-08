-- Preserve existing page IDs, routes and layouts on installations with PageDefinition.
SET @rename_page_definition = IF(
    EXISTS (
        SELECT 1 FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND BINARY TABLE_NAME = 'PageDefinition'
    ) AND NOT EXISTS (
        SELECT 1 FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND BINARY TABLE_NAME = 'PageView'
    ),
    'ALTER TABLE PageDefinition RENAME COLUMN page_definition_id TO page_view_id, RENAME INDEX page_definition_route TO page_view_route, RENAME TO PageView',
    'SELECT 1'
);
PREPARE rename_page_definition FROM @rename_page_definition;
EXECUTE rename_page_definition;
DEALLOCATE PREPARE rename_page_definition;
