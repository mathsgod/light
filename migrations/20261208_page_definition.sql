CREATE TABLE IF NOT EXISTS PageDefinition (
    page_definition_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(160) NOT NULL,
    route_pattern VARCHAR(191) NOT NULL,
    permission VARCHAR(128) NOT NULL,
    status VARCHAR(16) NOT NULL,
    definition JSON NOT NULL,
    PRIMARY KEY (page_definition_id),
    UNIQUE KEY page_definition_route (route_pattern)
);
