-- Apply after 20261130_user_permissions.sql, or on a schema that already has Permission.user_id.
START TRANSACTION;

DELETE legacy
FROM `Permission` AS legacy
JOIN `Permission` AS current_grant
    ON current_grant.`user_id` <=> legacy.`user_id`
    AND current_grant.`role` <=> legacy.`role`
    AND current_grant.`value` = CONCAT('mail_log', SUBSTRING(legacy.`value`, 8))
WHERE legacy.`value` IN ('maillog.list', 'maillog.*');

UPDATE `Permission`
SET `value` = CONCAT('mail_log', SUBSTRING(`value`, 8))
WHERE `value` IN ('maillog.list', 'maillog.*');

COMMIT;
