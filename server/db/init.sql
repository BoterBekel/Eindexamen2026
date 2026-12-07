CREATE DATABASE IF NOT EXISTS `Eindexamen2026`;
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `Eindexamen2026`;

CREATE TABLE IF NOT EXISTS `Houses` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `type` ENUM('T', 'W') NOT NULL,
  `house_number` SMALLINT UNSIGNED NOT NULL,
  `is_rentable` BOOLEAN NOT NULL DEFAULT TRUE,
  `capacity` TINYINT UNSIGNED NOT NULL DEFAULT 6,
  `cleaning_prices` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
  `pets_allowed` BOOLEAN NOT NULL DEFAULT FALSE,
  `appliances` TEXT NOT NULL DEFAULT 'vaatwasser, televisie',
  `single_beds` TINYINT UNSIGNED NOT NULL DEFAULT 2,
  `double_beds` TINYINT UNSIGNED NOT NULL DEFAULT 2,
  `has_internet` BOOLEAN NOT NULL DEFAULT TRUE,
  `owner_id` INT UNSIGNED NULL,
  `description` TEXT NOT NULL DEFAULT 'Beschrijving van het huis',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB;

INSERT INTO `houses` (`type`, `house_number`, `is_rentable`, `capacity`, `cleaning_prices`) VALUES 
-- W houses (1-20) - capacity: 8, cleaning price: 50
('W', 1, TRUE, 8, 50.00), ('W', 2, TRUE, 8, 50.00), ('W', 3, TRUE, 8, 50.00), ('W', 4, TRUE, 8, 50.00), ('W', 5, TRUE, 8, 50.00), ('W', 6, FALSE, 8, 50.00), ('W', 7, FALSE, 8, 50.00), ('W', 8, TRUE, 8, 50.00), ('W', 9, TRUE, 8, 50.00), ('W', 10, FALSE, 8, 50.00), ('W', 11, FALSE, 8, 50.00), ('W', 12, TRUE, 8, 50.00), ('W', 13, TRUE, 8, 50.00), ('W', 14, TRUE, 8, 50.00), ('W', 15, TRUE, 8, 50.00), ('W', 16, TRUE, 8, 50.00), ('W', 17, TRUE, 8, 50.00), ('W', 18, TRUE, 8, 50.00), ('W', 19, FALSE, 8, 50.00), ('W', 20, TRUE, 8, 50.00),
-- T houses (1-50) - capacity: 6, cleaning price: 30
('T', 1, FALSE, 6, 30.00), ('T', 2, FALSE, 6, 30.00), ('T', 3, FALSE, 6, 30.00), ('T', 4, TRUE, 6, 30.00), ('T', 5, FALSE, 6, 30.00), ('T', 6, TRUE, 6, 30.00), ('T', 7, TRUE, 6, 30.00), ('T', 8, TRUE, 6, 30.00), ('T', 9, TRUE, 6, 30.00), ('T', 10, TRUE, 6, 30.00), ('T', 11, TRUE, 6, 30.00), ('T', 12, TRUE, 6, 30.00), ('T', 13, TRUE, 6, 30.00), ('T', 14, TRUE, 6, 30.00), ('T', 15, TRUE, 6, 30.00), ('T', 16, TRUE, 6, 30.00), ('T', 17, TRUE, 6, 30.00), ('T', 18, TRUE, 6, 30.00), ('T', 19, TRUE, 6, 30.00), ('T', 20, FALSE, 6, 30.00), ('T', 21, TRUE, 6, 30.00), ('T', 22, FALSE, 6, 30.00), ('T', 23, TRUE, 6, 30.00), ('T', 24, TRUE, 6, 30.00), ('T', 25, TRUE, 6, 30.00), ('T', 26, TRUE, 6, 30.00), ('T', 27, FALSE, 6, 30.00), ('T', 28, TRUE, 6, 30.00), ('T', 29, TRUE, 6, 30.00), ('T', 30, FALSE, 6, 30.00), ('T', 31, TRUE, 6, 30.00), ('T', 32, FALSE, 6, 30.00), ('T', 33, TRUE, 6, 30.00), ('T', 34, TRUE, 6, 30.00), ('T', 35, TRUE, 6, 30.00), ('T', 36, TRUE, 6, 30.00), ('T', 37, TRUE, 6, 30.00), ('T', 38, TRUE, 6, 30.00), ('T', 39, TRUE, 6, 30.00), ('T', 40, TRUE, 6, 30.00), ('T', 41, TRUE, 6, 30.00), ('T', 42, TRUE, 6, 30.00), ('T', 43, TRUE, 6, 30.00), ('T', 44, TRUE, 6, 30.00), ('T', 45, FALSE, 6, 30.00), ('T', 46, TRUE, 6, 30.00), ('T', 47, FALSE, 6, 30.00), ('T', 48, TRUE, 6, 30.00), ('T', 49, TRUE, 6, 30.00), ('T', 50, TRUE, 6, 30.00);




CREATE TABLE IF NOT EXISTS `users` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(50) NOT NULL,
  `email` VARCHAR(100) NOT NULL,
  `role` ENUM('customer', 'owner', 'admin') NOT NULL DEFAULT 'customer',
  `password` VARCHAR(255) NOT NULL,
  `phone` VARCHAR(15) NOT NULL,
  `postal_code` VARCHAR(10) NOT NULL,
  `area` VARCHAR(50) NOT NULL,
  `bank_account_nr` VARCHAR(34) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB;

INSERT INTO `users` (`name`, `email`, `role`, `password`, `phone`, `postal_code`, `area`, `bank_account_nr`) VALUES 
('John Doe', 'john@gmail.com', 'customer', 'hashed_password_1', '1234567890', '1234AB', 'Area 1', 'NL91ABNA0417164300'),
('Jane Smith', 'jane@gmail.com', 'owner', 'hashed_password_2', '0987654321', '5678CD', 'Area 2', 'NL91ABNA0417164301'),
('Admin User', 'admin@gmail.com', 'admin', 'hashed_password_3', '1122334455', '9101EF', 'Area 3', 'NL91ABNA0417164302');






CREATE TABLE IF NOT EXISTS `reservations` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `tenant_id` INT NOT NULL,
  `house_id` INT NOT NULL,
  `start_date` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `end_date` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `price` DECIMAL(10, 2) NOT NULL,
  `reservation_number` VARCHAR(20) NOT NULL,
  `preference_booking` BOOLEAN NOT NULL DEFAULT FALSE,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  FOREIGN KEY (`tenant_id`) REFERENCES `users`(`id`),
  FOREIGN KEY (`house_id`) REFERENCES `Houses`(`id`)
) ENGINE=InnoDB;

INSERT INTO `reservations` (`tenant_id`, `house_id`, `start_date`, `end_date`, `price`, `reservation_number`, `preference_booking`) VALUES 
(1, 1, '2024-07-01 14:00:00', '2024-07-08 10:00:00', 500.00, 'RES1234567890', FALSE),
(2, 1, '2024-08-15 14:00:00', '2024-08-22 10:00:00', 600.00, 'RES0987654321', TRUE);




CREATE TABLE IF NOT EXISTS `vacation_days` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `holiday_name` VARCHAR(50) NOT NULL,
  `region` ENUM('Noord', 'Midden', 'Zuid') NOT NULL,
  `start_date` DATE NOT NULL,
  `end_date` DATE NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vacation_days_period` (`holiday_name`, `region`, `start_date`),
  CONSTRAINT `chk_vacation_days_dates` CHECK (`end_date` >= `start_date`)
) ENGINE=InnoDB;

INSERT IGNORE INTO `vacation_days` (`holiday_name`, `region`, `start_date`, `end_date`) VALUES
('Herfstvakantie', 'Noord', '2026-10-10', '2026-10-18'),
('Kerstvakantie', 'Noord', '2026-12-19', '2027-01-03'),
('Voorjaarsvakantie', 'Noord', '2027-02-20', '2027-02-28'),
('Meivakantie', 'Noord', '2027-04-24', '2027-05-02'),
('Zomervakantie', 'Noord', '2027-07-10', '2027-08-22');
('Herfstvakantie', 'Noord', '2027-10-10', '2027-10-18'),
('Kerstvakantie', 'Noord', '2027-12-19', '2028-01-03'),
('Voorjaarsvakantie', 'Noord', '2028-02-20', '2028-02-28'),
('Meivakantie', 'Noord', '2028-04-24', '2028-05-02'),
('Zomervakantie', 'Noord', '2028-07-10', '2028-08-22');

