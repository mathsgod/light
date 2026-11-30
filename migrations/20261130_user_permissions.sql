-- Apply to databases with the stock Permission table.
ALTER TABLE `Permission`
    ADD COLUMN `user_id` INT UNSIGNED NULL,
    ADD UNIQUE KEY `permission_user_value` (`user_id`, `value`),
    ADD CONSTRAINT `permission_user_fk` FOREIGN KEY (`user_id`) REFERENCES `User` (`user_id`)
        ON DELETE CASCADE ON UPDATE CASCADE;
