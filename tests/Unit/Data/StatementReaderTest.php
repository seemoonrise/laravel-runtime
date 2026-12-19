<?php

// Unit tests for StatementReader (R90): it turns a mysqldump file's lines into the statements moonrise:data:load runs,
// a statement ending where a line ends with the delimiter (mysqldump escapes newlines inside values), so multi-line
// CREATEs stay whole, extended INSERTs whose strings hold ';', '\n' escapes and quotes stay whole, DELIMITER ;; blocks
// and /*!50003 ... */;; triggers are honoured, DEFINER clauses are stripped (RDS refuses another definer), comment and
// blank lines are skipped, and the table of each INSERT and CREATE TABLE is named.

namespace Moonrise\Runtime\Tests\Unit\Data;

use Moonrise\Runtime\Data\StatementReader;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StatementReaderTest extends TestCase
{
    #[Test]
    public function a_multi_line_create_table_is_one_statement_naming_its_table(): void
    {
        $create = "CREATE TABLE `users` (\n  `id` bigint unsigned NOT NULL AUTO_INCREMENT,\n  `note` varchar(255) DEFAULT ';',\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;\n";

        $statements = $this->read("DROP TABLE IF EXISTS `users`;\n/*!40101 SET @saved_cs_client     = @@character_set_client */;\n/*!50503 SET character_set_client = utf8mb4 */;\n".$create);

        $this->assertCount(4, $statements);
        $this->assertSame(substr($create, 0, -2), $statements[3]['sql'], 'the whole CREATE, without its delimiter');
        $this->assertSame('users', $statements[3]['createTable']);
        $this->assertNull($statements[3]['insertInto']);
        $this->assertSame([null, null, null], array_column(array_slice($statements, 0, 3), 'createTable'));
    }

    #[Test]
    public function an_extended_insert_whose_strings_hold_semicolons_escaped_newlines_and_quotes_is_one_statement(): void
    {
        $insert = "INSERT INTO `posts` VALUES (1,'a;b','line one\\nline two;','it\\'s; done',''),(2,'ends with;\\n','say \\\"hi\\\";','\\\\;',NULL),(3,'x','y','z','w;');";

        $statements = $this->read($insert."\nINSERT INTO `posts` VALUES (4,'','','','');\n");

        $this->assertCount(2, $statements);
        $this->assertSame(substr($insert, 0, -1), $statements[0]['sql']);
        $this->assertSame(['posts', 'posts'], array_column($statements, 'insertInto'));
        $this->assertSame([null, null], array_column($statements, 'createTable'));
    }

    #[Test]
    public function a_delimiter_block_keeps_a_trigger_body_whole_and_strips_its_definer(): void
    {
        $dump = <<<'SQL'
            /*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
            /*!50003 SET sql_mode              = 'NO_ENGINE_SUBSTITUTION' */ ;
            DELIMITER ;;
            /*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `users_before_insert` BEFORE INSERT ON `users` FOR EACH ROW BEGIN
              SET NEW.name = UPPER(NEW.name);
              SET NEW.note = 'a;b';
            END */;;
            DELIMITER ;
            /*!50003 SET sql_mode              = @saved_sql_mode */ ;
            SQL;

        $statements = $this->read($dump."\n");

        $this->assertCount(4, $statements, 'DELIMITER lines are the client\'s, never statements');
        $this->assertSame("/*!50003 CREATE*/ /*!50017*/ /*!50003 TRIGGER `users_before_insert` BEFORE INSERT ON `users` FOR EACH ROW BEGIN\n  SET NEW.name = UPPER(NEW.name);\n  SET NEW.note = 'a;b';\nEND */", $statements[2]['sql']);
        $this->assertSame('/*!50003 SET sql_mode              = @saved_sql_mode */ ', $statements[3]['sql'], 'back to ; after DELIMITER ;');
    }

    #[Test]
    public function a_one_line_versioned_trigger_ends_at_its_double_delimiter(): void
    {
        $statements = $this->read("DELIMITER ;;\n/*!50003 CREATE*/ /*!50017 DEFINER=`app`@`%`*/ /*!50003 TRIGGER `t_bi` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.a = 1 */;;\nDELIMITER ;\nINSERT INTO `t` VALUES (1);\n");

        $this->assertSame(['/*!50003 CREATE*/ /*!50017*/ /*!50003 TRIGGER `t_bi` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.a = 1 */', 'INSERT INTO `t` VALUES (1)'], array_column($statements, 'sql'));
    }

    #[Test]
    public function a_views_definer_is_stripped_and_its_security_kept(): void
    {
        $statements = $this->read("/*!50001 CREATE ALGORITHM=UNDEFINED */\n/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */\n/*!50001 VIEW `active_users` AS select `users`.`id` AS `id` from `users` */;\n");

        $this->assertSame(["/*!50001 CREATE ALGORITHM=UNDEFINED */\n/*!50013 SQL SECURITY DEFINER */\n/*!50001 VIEW `active_users` AS select `users`.`id` AS `id` from `users` */"], array_column($statements, 'sql'));
    }

    #[Test]
    public function a_definer_of_any_quoting_is_stripped_from_a_create(): void
    {
        $statements = $this->read("CREATE DEFINER='admin'@'10.0.0.%' TRIGGER t1 BEFORE INSERT ON t FOR EACH ROW SET NEW.a = 1;\nCREATE DEFINER=admin@localhost VIEW v AS SELECT 1;\n");

        $this->assertSame(['CREATE TRIGGER t1 BEFORE INSERT ON t FOR EACH ROW SET NEW.a = 1', 'CREATE VIEW v AS SELECT 1'], array_column($statements, 'sql'));
    }

    #[Test]
    public function definer_text_inside_data_or_a_table_is_never_touched(): void
    {
        $insert = "INSERT INTO `notes` VALUES (1,'DEFINER=`root`@`localhost`')";
        $create = "CREATE TABLE `notes` (\n  `body` varchar(64) DEFAULT 'DEFINER=`root`@`localhost`'\n)";

        $statements = $this->read($insert.";\n".$create.";\n");

        $this->assertSame([$insert, $create], array_column($statements, 'sql'));
    }

    #[Test]
    public function comment_and_blank_lines_are_skipped_and_the_closing_comments_are_kept(): void
    {
        $reader = new StatementReader($this->lines("-- MySQL dump 10.13  Distrib 8.0.40\n--\n-- Host: db    Database: app\n\n/*!40101 SET NAMES utf8mb4 */;\n\n-- Dumping data for table `users`\n--\n\nINSERT INTO `users` VALUES (1);\n/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;\n\n-- Dump completed on 2026-12-19 21:40:00\n-- moonrise-dump {\"format\":1}\n"));

        $statements = iterator_to_array($reader->statements(), false);

        $this->assertSame(['/*!40101 SET NAMES utf8mb4 */', 'INSERT INTO `users` VALUES (1)', '/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */'], array_column($statements, 'sql'));
        $this->assertSame(['-- Dump completed on 2026-12-19 21:40:00', '-- moonrise-dump {"format":1}'], $reader->closingComments(), 'only the comments after the last statement');
        $this->assertSame('', $reader->leftover());
    }

    #[Test]
    public function each_stored_program_and_view_is_named_by_its_kind(): void
    {
        $statements = $this->read(implode("\n", [
            'DELIMITER ;;',
            '/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `t_bi` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.a = 1 */;;',
            'CREATE DEFINER=`root`@`localhost` PROCEDURE `tidy`()',
            'BEGIN',
            '  DELETE FROM t;',
            'END ;;',
            'CREATE DEFINER=`root`@`localhost` FUNCTION `one`() RETURNS int DETERMINISTIC RETURN 1 ;;',
            '/*!50106 CREATE*/ /*!50117 DEFINER=`root`@`localhost`*/ /*!50106 EVENT `nightly` ON SCHEDULE EVERY 1 DAY DO DELETE FROM t */ ;;',
            'DELIMITER ;',
            '/*!50001 CREATE VIEW `v` AS SELECT 1 AS `trigger`*/;',
            'CREATE TABLE `procedure_log` (`a` int);',
            'INSERT INTO `t` VALUES (\'CREATE TRIGGER\');',
            '',
        ]));

        $this->assertSame(['trigger', 'procedure', 'function', 'event', 'view', null, null], array_column($statements, 'program'));
    }

    #[Test]
    public function a_comment_line_inside_a_statement_stays_part_of_it(): void
    {
        $statements = $this->read("DELIMITER ;;\nCREATE TRIGGER t1 BEFORE INSERT ON t FOR EACH ROW BEGIN\n-- keep this\n  SET NEW.a = 1;\nEND;;\nDELIMITER ;\n");

        $this->assertSame(["CREATE TRIGGER t1 BEFORE INSERT ON t FOR EACH ROW BEGIN\n-- keep this\n  SET NEW.a = 1;\nEND"], array_column($statements, 'sql'));
    }

    #[Test]
    public function quoted_table_names_are_read_back_exactly(): void
    {
        $statements = $this->read("INSERT INTO `we``ird name` VALUES (1);\nCREATE TABLE IF NOT EXISTS `we``ird name` (`a` int);\nINSERT IGNORE INTO plain_name VALUES (2);\ninsert into `lower` values (3);\n");

        $this->assertSame(['we`ird name', null, 'plain_name', 'lower'], array_column($statements, 'insertInto'));
        $this->assertSame([null, 'we`ird name', null, null], array_column($statements, 'createTable'));
    }

    #[Test]
    public function a_statement_that_never_ends_is_left_over_and_never_yielded(): void
    {
        $reader = new StatementReader($this->lines("INSERT INTO `a` VALUES (1);\nINSERT INTO `a` VALUES (2),\n(3"));

        $statements = iterator_to_array($reader->statements(), false);

        $this->assertSame(['INSERT INTO `a` VALUES (1)'], array_column($statements, 'sql'));
        $this->assertSame("INSERT INTO `a` VALUES (2),\n(3", $reader->leftover());
    }

    #[Test]
    public function the_mariadb_sandbox_line_is_skipped(): void
    {
        $statements = $this->read("/*M!999999\\- enable the sandbox mode */ \n-- MariaDB dump 10.19\n/*!40101 SET NAMES utf8mb4 */;\n");

        $this->assertSame(['/*!40101 SET NAMES utf8mb4 */'], array_column($statements, 'sql'));
    }

    /**
     * @return list<array{sql: string, insertInto: ?string, createTable: ?string, program: ?string}>
     */
    private function read(string $dump): array
    {
        return iterator_to_array((new StatementReader($this->lines($dump)))->statements(), false);
    }

    /**
     * Lines as GzipLines yields them: each with its newline, the last without one when the file has none.
     *
     * @return list<string>
     */
    private function lines(string $dump): array
    {
        return preg_split('/(?<=\n)/', $dump, -1, PREG_SPLIT_NO_EMPTY);
    }
}
