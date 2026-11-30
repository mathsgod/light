-- Apply after 20261130_user_permissions.sql, or on a schema that already has Permission.user_id.
START TRANSACTION;

-- An existing grant under the new key already covers the same role or user.
DELETE legacy
FROM `Permission` AS legacy
JOIN `Permission` AS current_grant
    ON current_grant.`user_id` <=> legacy.`user_id`
    AND current_grant.`role` <=> legacy.`role`
    AND current_grant.`value` = CONCAT('system_value', SUBSTRING(legacy.`value`, 12))
WHERE legacy.`value` IN ('systemvalue.index', 'systemvalue.list', 'systemvalue.add',
    'systemvalue.update', 'systemvalue.delete', 'systemvalue.*');

UPDATE `Permission`
SET `value` = CONCAT('system_value', SUBSTRING(`value`, 12))
WHERE `value` IN ('systemvalue.index', 'systemvalue.list', 'systemvalue.add',
    'systemvalue.update', 'systemvalue.delete', 'systemvalue.*');

COMMIT;
