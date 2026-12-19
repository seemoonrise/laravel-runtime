-- MySQL dump 10.13  Distrib 8.4.13, for macos26.6 (arm64)
--
-- Host: cloud-db    Database: app
-- ------------------------------------------------------
-- Server version	8.4.13

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!50503 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Temporary view structure for view `active_users`
--

DROP TABLE IF EXISTS `active_users`;
/*!50001 DROP VIEW IF EXISTS `active_users`*/;
SET @saved_cs_client     = @@character_set_client;
/*!50503 SET character_set_client = utf8mb4 */;
/*!50001 CREATE VIEW `active_users` AS SELECT 
 1 AS `id`,
 1 AS `name`*/;
SET character_set_client = @saved_cs_client;

--
-- Table structure for table `cache`
--

DROP TABLE IF EXISTS `cache`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cache` (
  `key` varchar(255) NOT NULL,
  `value` mediumtext NOT NULL,
  `expiration` int NOT NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `cache`
--

/*!40000 ALTER TABLE `cache` DISABLE KEYS */;
INSERT INTO `cache` VALUES ('laravel_cache:settings','s:2:\"on\";',1999999999);
/*!40000 ALTER TABLE `cache` ENABLE KEYS */;

--
-- Table structure for table `cache_locks`
--

DROP TABLE IF EXISTS `cache_locks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cache_locks` (
  `key` varchar(255) NOT NULL,
  `owner` varchar(255) NOT NULL,
  `expiration` int NOT NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `cache_locks`
--

/*!40000 ALTER TABLE `cache_locks` DISABLE KEYS */;
INSERT INTO `cache_locks` VALUES ('laravel_cache:framework/schedule-abc','owner-1',1999999999);
/*!40000 ALTER TABLE `cache_locks` ENABLE KEYS */;

--
-- Table structure for table `failed_jobs`
--

DROP TABLE IF EXISTS `failed_jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `failed_jobs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `uuid` varchar(255) NOT NULL,
  `connection` text NOT NULL,
  `queue` text NOT NULL,
  `payload` longtext NOT NULL,
  `exception` longtext NOT NULL,
  `failed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uuid` (`uuid`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `failed_jobs`
--

/*!40000 ALTER TABLE `failed_jobs` DISABLE KEYS */;
INSERT INTO `failed_jobs` VALUES (1,'0f9a1c3e-0000-4000-8000-000000000001','database','default','{}','RuntimeException: boom','2026-12-19 14:38:44');
/*!40000 ALTER TABLE `failed_jobs` ENABLE KEYS */;

--
-- Table structure for table `jobs`
--

DROP TABLE IF EXISTS `jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `jobs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `queue` varchar(255) NOT NULL,
  `payload` longtext NOT NULL,
  `attempts` tinyint unsigned NOT NULL,
  `reserved_at` int unsigned DEFAULT NULL,
  `available_at` int unsigned NOT NULL,
  `created_at` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `jobs_queue_index` (`queue`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `jobs`
--

/*!40000 ALTER TABLE `jobs` DISABLE KEYS */;
INSERT INTO `jobs` VALUES (1,'default','{\"displayName\":\"App\\\\Jobs\\\\SendInvoice\"}',0,NULL,1766000000,1766000000),(2,'emails','{}',1,NULL,1766000000,1766000000);
/*!40000 ALTER TABLE `jobs` ENABLE KEYS */;

--
-- Table structure for table `migrations`
--

DROP TABLE IF EXISTS `migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `migrations` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) NOT NULL,
  `batch` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `migrations`
--

/*!40000 ALTER TABLE `migrations` DISABLE KEYS */;
INSERT INTO `migrations` VALUES (1,'0001_01_01_000000_create_users_table',1),(2,'2026_12_01_000000_create_posts_table',2);
/*!40000 ALTER TABLE `migrations` ENABLE KEYS */;

--
-- Table structure for table `posts`
--

DROP TABLE IF EXISTS `posts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `posts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `body` longtext NOT NULL,
  `avatar` blob,
  PRIMARY KEY (`id`),
  KEY `posts_user_id_foreign` (`user_id`),
  CONSTRAINT `posts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `posts`
--

/*!40000 ALTER TABLE `posts` DISABLE KEYS */;
INSERT INTO `posts` VALUES (1,1,'INSERT INTO users VALUES (1); -- not a statement\n);',0x00FF0A0D3B27),(2,1,'DEFINER=`root`@`localhost`',NULL),(3,3,'long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;long;',NULL);
/*!40000 ALTER TABLE `posts` ENABLE KEYS */;

--
-- Table structure for table `report_jobs`
--

DROP TABLE IF EXISTS `report_jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `report_jobs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `queue` varchar(255) NOT NULL,
  `payload` longtext NOT NULL,
  `attempts` tinyint unsigned NOT NULL,
  `reserved_at` int unsigned DEFAULT NULL,
  `available_at` int unsigned NOT NULL,
  `created_at` int unsigned NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `report_jobs`
--

/*!40000 ALTER TABLE `report_jobs` DISABLE KEYS */;
INSERT INTO `report_jobs` VALUES (1,'reports','{}',0,NULL,1766000000,1766000000);
/*!40000 ALTER TABLE `report_jobs` ENABLE KEYS */;

--
-- Table structure for table `users`
--

DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `users` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `note` text,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `users`
--

/*!40000 ALTER TABLE `users` DISABLE KEYS */;
INSERT INTO `users` VALUES (1,'Ada; Lovelace','ada@example.test','line one\nline two;','2026-12-01 03:00:00'),(2,'O\'Brien \"the\" \\ admin','ob@example.test',NULL,'2026-12-02 04:30:00'),(3,'Ünïcødé 名前','uni@example.test','emoji 🌙;',NULL);
/*!40000 ALTER TABLE `users` ENABLE KEYS */;

--
-- Final view structure for view `active_users`
--

/*!50001 DROP VIEW IF EXISTS `active_users`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_0900_ai_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
/*!50001 VIEW `active_users` AS select `users`.`id` AS `id`,`users`.`name` AS `name` from `users` where (`users`.`note` is not null) */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-12-19 21:38:45
