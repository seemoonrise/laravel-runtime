<?php

// Unit tests for VariableList: the one list of environment names Moonrise, AWS, Lambda, ECS, the OS or the images
// set (M3-D9), read from resources/moonrise-variables.json by the loader, the control plane's save and the compiler.

namespace Moonrise\Runtime\Tests\Unit\Config;

use InvalidArgumentException;
use Moonrise\Runtime\Config\VariableCategory;
use Moonrise\Runtime\Config\VariableList;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class VariableListTest extends TestCase
{
    #[Test]
    #[TestWith(['APP_ENV'])]
    #[TestWith(['APP_DEBUG'])]
    #[TestWith(['APP_URL'])]
    #[TestWith(['LOG_CHANNEL'])]
    #[TestWith(['MOONRISE_PUBLIC_URL'])]
    #[TestWith(['MOONRISE_RELEASE'])]
    #[TestWith(['MOONRISE_RELEASE_PARAMETER'])]
    #[TestWith(['MOONRISE_EDGE_SECRET'])]
    #[TestWith(['MOONRISE_WORKER_QUEUES'])]
    #[TestWith(['MOONRISE_CONFIG_SHA256'])]
    #[TestWith(['MOONRISE_PROCESS_MANAGER'])]
    #[TestWith(['MOONRISE_QUEUE_WORK_OPTIONS'])]
    #[TestWith(['SQS_PREFIX'])]
    #[TestWith(['SQS_LAMBDA_JOBS_QUEUE'])]
    #[TestWith(['SQS_SUFFIX'])]
    #[TestWith(['AWS_REGION'])]
    #[TestWith(['AWS_DEFAULT_REGION'])]
    #[TestWith(['AWS_LAMBDA_FUNCTION_NAME'])]
    #[TestWith(['AWS_EXECUTION_ENV'])]
    #[TestWith(['AWS_ACCESS_KEY_ID'])]
    #[TestWith(['AWS_ACCESS_KEY'])]
    #[TestWith(['AWS_SECRET_ACCESS_KEY'])]
    #[TestWith(['AWS_SESSION_TOKEN'])]
    #[TestWith(['AWS_CONTAINER_CREDENTIALS_RELATIVE_URI'])]
    #[TestWith(['AWS_WEB_IDENTITY_TOKEN_FILE'])]
    #[TestWith(['AWS_PROFILE'])]
    #[TestWith(['AWS_ENDPOINT_URL'])]
    #[TestWith(['AWS_ENDPOINT_URL_SSM'])]
    #[TestWith(['BREF_RUNTIME'])]
    #[TestWith(['BREF_BINARY_RESPONSES'])]
    #[TestWith(['LAMBDA_RUNTIME_DIR'])]
    #[TestWith(['LAMBDA_TASK_ROOT'])]
    #[TestWith(['_HANDLER'])]
    #[TestWith(['_X_AMZN_TRACE_ID'])]
    #[TestWith(['PATH'])]
    #[TestWith(['HOME'])]
    #[TestWith(['HOSTNAME'])]
    #[TestWith(['LD_PRELOAD'])]
    #[TestWith(['ECS_CONTAINER_METADATA_URI_V4'])]
    #[TestWith(['ECS_AGENT_URI'])]
    #[TestWith(['TZ'])]
    #[TestWith(['LANG'])]
    #[TestWith(['PHP_INI_DIR'])]
    public function names_moonrise_or_the_platform_always_sets_are_always_refused(string $name): void
    {
        $this->assertSame(VariableCategory::Always, VariableList::shared()->categoryOf($name));
    }

    #[Test]
    #[TestWith(['DB_CONNECTION'])]
    #[TestWith(['DB_HOST'])]
    #[TestWith(['DB_PORT'])]
    #[TestWith(['DB_DATABASE'])]
    #[TestWith(['DB_USERNAME'])]
    #[TestWith(['DB_PASSWORD'])]
    public function database_names_belong_to_a_managed_database(string $name): void
    {
        $this->assertSame(VariableCategory::ManagedDatabase, VariableList::shared()->categoryOf($name));
    }

    #[Test]
    #[TestWith(['REDIS_CLIENT'])]
    #[TestWith(['REDIS_URL'])]
    #[TestWith(['REDIS_PASSWORD'])]
    #[TestWith(['SESSION_DRIVER'])]
    #[TestWith(['SESSION_SECURE_COOKIE'])]
    #[TestWith(['CACHE_STORE'])]
    public function cache_names_belong_to_a_managed_cache(string $name): void
    {
        $this->assertSame(VariableCategory::ManagedCache, VariableList::shared()->categoryOf($name));
    }

    /**
     * M6-D1: AWS_BUCKET is the compiler's only while the default bucket is managed; an attached default's is the app's,
     * so the loader never refuses it in a bundle.
     */
    #[Test]
    public function the_default_bucket_name_belongs_to_a_managed_bucket_and_is_not_always(): void
    {
        $this->assertSame(VariableCategory::ManagedBucket, VariableList::shared()->categoryOf('AWS_BUCKET'));
        $this->assertFalse(VariableList::shared()->isAlways('AWS_BUCKET'));
    }

    /**
     * R-S3E-1: the default disk's other names go with AWS_BUCKET, so an attached default's stay the app's and the loader
     * never refuses them in a bundle; AWS_ENDPOINT_URL steers every SDK call, so it is always Moonrise's.
     */
    #[Test]
    #[TestWith(['AWS_URL'])]
    #[TestWith(['AWS_ENDPOINT'])]
    #[TestWith(['AWS_USE_PATH_STYLE_ENDPOINT'])]
    public function the_default_disks_other_names_belong_to_a_managed_bucket_and_are_not_always(string $name): void
    {
        $this->assertSame(VariableCategory::ManagedBucket, VariableList::shared()->categoryOf($name));
        $this->assertFalse(VariableList::shared()->isAlways($name));
        $this->assertTrue(VariableList::shared()->isAlways('AWS_ENDPOINT_URL'));
    }

    /**
     * M6-D4: managed Reverb's connection settings are the compiler's only while it runs the environment's Reverb, so the
     * loader never refuses them in a bundle (an app on its own Reverb sets them); its allowed origins are always its own.
     */
    #[Test]
    public function managed_reverbs_settings_belong_to_managed_reverb_and_its_origins_are_always(): void
    {
        foreach (['REVERB_HOST', 'REVERB_PORT', 'REVERB_SCHEME', 'REVERB_APP_ID', 'REVERB_APP_KEY', 'REVERB_APP_SECRET'] as $name) {
            $this->assertSame(VariableCategory::ManagedReverb, VariableList::shared()->categoryOf($name), $name);
            $this->assertFalse(VariableList::shared()->isAlways($name), $name);
        }

        $this->assertTrue(VariableList::shared()->isAlways('REVERB_ALLOWED_ORIGINS'));
    }

    #[Test]
    public function a_routed_queues_name_is_its_own_category_and_not_always(): void
    {
        $list = VariableList::fromJson($this->listJson([
            ['name' => 'QUEUE_CONNECTION', 'category' => 'routed-queues', 'setBy' => ['compiler'], 'reason' => 'The router while queues are routed.'],
        ]));

        $this->assertSame(VariableCategory::RoutedQueues, $list->categoryOf('QUEUE_CONNECTION'));
        $this->assertFalse($list->isAlways('QUEUE_CONNECTION'));
    }

    /**
     * M6-D10: the compiler writes it into the task definition; a bundle holding it would make the merge refuse a
     * one-off task's override (the capabilities probe), so no bundle may.
     */
    #[Test]
    public function the_previous_app_keys_are_always_moonrises(): void
    {
        $this->assertSame(VariableCategory::Always, VariableList::shared()->categoryOf('APP_PREVIOUS_KEYS'));
    }

    #[Test]
    public function the_app_key_can_be_overridden(): void
    {
        $this->assertSame(VariableCategory::Overridable, VariableList::shared()->categoryOf('APP_KEY'));
    }

    /** The default disk's AWS_URL, AWS_ENDPOINT and AWS_USE_PATH_STYLE_ENDPOINT moved to managed-bucket (R-S3E-1). */
    #[Test]
    #[TestWith(['MAIL_HOST'])]
    #[TestWith(['SQS_QUEUE'])]
    #[TestWith(['app_env'])]
    #[TestWith(['MOONRISE'])]
    public function names_nobody_else_sets_are_the_apps_own(string $name): void
    {
        $this->assertNull(VariableList::shared()->categoryOf($name));
    }

    #[Test]
    public function a_star_matches_any_run_of_name_characters_including_none(): void
    {
        $list = VariableList::fromJson($this->listJson([['name' => 'SQS_*_QUEUE', 'category' => 'always']]));

        $this->assertSame(VariableCategory::Always, $list->categoryOf('SQS__QUEUE'));
        $this->assertSame(VariableCategory::Always, $list->categoryOf('SQS_A_B_QUEUE'));
        $this->assertNull($list->categoryOf('SQS_A_QUEUE_X'));
    }

    #[Test]
    public function an_exact_entry_wins_over_a_pattern(): void
    {
        $list = VariableList::fromJson($this->listJson([
            ['name' => 'DB_*', 'category' => 'always'],
            ['name' => 'DB_HOST', 'category' => 'managed-database'],
        ]));

        $this->assertSame(VariableCategory::ManagedDatabase, $list->categoryOf('DB_HOST'));
        $this->assertSame(VariableCategory::Always, $list->categoryOf('DB_OTHER'));
    }

    #[Test]
    public function an_unknown_category_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('sometimes');

        VariableList::fromJson($this->listJson([['name' => 'X', 'category' => 'sometimes']]));
    }

    #[Test]
    public function an_unknown_field_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('colour');

        VariableList::fromJson($this->listJson([['name' => 'X', 'category' => 'always', 'colour' => 'red']]));
    }

    #[Test]
    public function a_name_listed_twice_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('X');

        VariableList::fromJson($this->listJson([
            ['name' => 'X', 'category' => 'always'],
            ['name' => 'X', 'category' => 'overridable'],
        ]));
    }

    #[Test]
    #[TestWith(['1ABC'])]
    #[TestWith(['A-B'])]
    #[TestWith(['A B'])]
    #[TestWith([''])]
    public function a_name_that_is_not_an_environment_name_or_pattern_is_refused(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        VariableList::fromJson($this->listJson([['name' => $name, 'category' => 'always']]));
    }

    #[Test]
    public function an_unsupported_list_version_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('version');

        VariableList::fromJson(json_encode(['version' => 2, 'variables' => []]));
    }

    #[Test]
    public function every_shared_entry_says_who_sets_it_and_why(): void
    {
        $document = json_decode((string) file_get_contents(VariableList::sharedPath()), true);

        foreach ($document['variables'] as $entry) {
            $this->assertNotEmpty($entry['setBy'] ?? [], "{$entry['name']} names nobody who sets it.");
            $this->assertNotSame('', trim($entry['reason'] ?? ''), "{$entry['name']} gives no reason.");
        }
    }

    #[Test]
    public function the_default_region_is_documented_as_set_by_ecs_and_lambda_with_a_cutover_note(): void
    {
        $document = json_decode((string) file_get_contents(VariableList::sharedPath()), true);
        $entry = array_values(array_filter($document['variables'], fn (array $entry) => $entry['name'] === 'AWS_DEFAULT_REGION'))[0];

        $this->assertContains('ecs', $entry['setBy']);
        $this->assertContains('lambda', $entry['setBy']);
        $this->assertStringContainsString('AWS_DEFAULT_REGION', $document['description'], 'The cutover note belongs in the file\'s own description.');
        $this->assertStringContainsString('Cutover note: an app that saves AWS_DEFAULT_REGION', $document['description'], 'In plain words: the description names no checklist id (it is shown to people).');
    }

    #[Test]
    public function the_schema_documents_exactly_the_categories_the_runtime_knows(): void
    {
        $schema = json_decode((string) file_get_contents(dirname(VariableList::sharedPath()).'/moonrise-variables.schema.json'), true);

        $documented = $schema['$defs']['entry']['properties']['category']['enum'];
        $known = array_map(fn (VariableCategory $category) => $category->value, VariableCategory::cases());

        $this->assertSame($known, $documented);
    }

    /**
     * R42-RD-1: the list itself says REDIS_CLIENT may be saved, with one of a fixed set of values. It stays a
     * managed-cache name (refused for any other value, and with a cache attached it is the app's own).
     */
    #[Test]
    public function redis_client_may_be_saved_with_predis_or_phpredis_and_nothing_else(): void
    {
        $list = VariableList::shared();

        $this->assertSame(VariableCategory::ManagedCache, $list->categoryOf('REDIS_CLIENT'));
        $this->assertSame(['predis', 'phpredis'], $list->allowedValuesOf('REDIS_CLIENT'));
        $this->assertTrue($list->permits('REDIS_CLIENT', 'phpredis'));
        $this->assertTrue($list->permits('REDIS_CLIENT', 'predis'));
        $this->assertFalse($list->permits('REDIS_CLIENT', 'relay'));
        $this->assertFalse($list->permits('REDIS_CLIENT', 'PHPREDIS'));
        $this->assertFalse($list->permits('REDIS_CLIENT', ''));
    }

    #[Test]
    #[TestWith(['REDIS_URL'])]
    #[TestWith(['REDIS_PASSWORD'])]
    #[TestWith(['CACHE_STORE'])]
    #[TestWith(['SESSION_DRIVER'])]
    #[TestWith(['SESSION_SECURE_COOKIE'])]
    #[TestWith(['APP_KEY'])]
    #[TestWith(['MAIL_HOST'])]
    public function no_other_name_has_a_fixed_set_of_values(string $name): void
    {
        $this->assertNull(VariableList::shared()->allowedValuesOf($name));
        $this->assertTrue(VariableList::shared()->permits($name, 'anything'));
    }

    #[Test]
    public function the_redis_client_reason_says_predis_is_the_default_and_phpredis_is_the_apps_to_choose(): void
    {
        $document = json_decode((string) file_get_contents(VariableList::sharedPath()), true);
        $entry = array_values(array_filter($document['variables'], fn (array $entry) => $entry['name'] === 'REDIS_CLIENT'))[0];

        $this->assertStringContainsString('predis', $entry['reason']);
        $this->assertStringContainsString('phpredis', $entry['reason']);
        $this->assertStringContainsString('default', $entry['reason']);
    }

    #[Test]
    public function a_name_is_managed_when_the_environment_holds_another_name_of_its_category(): void
    {
        $list = VariableList::shared();

        $this->assertTrue($list->environmentHoldsAnotherOfCategoryOf('REDIS_CLIENT', ['REDIS_URL' => 'x']));
        $this->assertTrue($list->environmentHoldsAnotherOfCategoryOf('REDIS_CLIENT', ['PATH' => '/bin', 'SESSION_DRIVER' => 'redis']));
        $this->assertFalse($list->environmentHoldsAnotherOfCategoryOf('REDIS_CLIENT', ['REDIS_CLIENT' => 'predis']), 'Its own name is not another.');
        $this->assertFalse($list->environmentHoldsAnotherOfCategoryOf('REDIS_CLIENT', ['PATH' => '/bin', 'DB_HOST' => 'x']), 'A database name is another category.');
        $this->assertFalse($list->environmentHoldsAnotherOfCategoryOf('REDIS_CLIENT', []));
        $this->assertFalse($list->environmentHoldsAnotherOfCategoryOf('MAIL_HOST', ['MAIL_PORT' => '25']), 'A name the app owns has no category.');
    }

    #[Test]
    #[TestWith([[]])]
    #[TestWith(['predis'])]
    #[TestWith([['predis', 3]])]
    #[TestWith([['predis', 'predis']])]
    #[TestWith([['']])]
    public function a_list_of_values_that_is_empty_or_not_a_list_of_distinct_texts_is_refused(mixed $values): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('values');

        VariableList::fromJson($this->listJson([['name' => 'X_CLIENT', 'category' => 'managed-cache', 'values' => $values]]));
    }

    #[Test]
    public function the_schema_documents_exactly_the_fields_the_reader_accepts(): void
    {
        $schema = json_decode((string) file_get_contents(dirname(VariableList::sharedPath()).'/moonrise-variables.schema.json'), true);

        $this->assertEqualsCanonicalizing(VariableList::ENTRY_FIELDS, array_keys($schema['$defs']['entry']['properties']));
        $this->assertNotContains('values', $schema['$defs']['entry']['required']);
        $this->assertSame('array', $schema['$defs']['entry']['properties']['values']['type']);
    }

    /** @param list<array<string, mixed>> $variables */
    private function listJson(array $variables): string
    {
        return json_encode(['version' => 1, 'variables' => $variables]);
    }
}
