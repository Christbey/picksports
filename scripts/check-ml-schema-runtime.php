<?php

use App\Services\MLB\MlbTabularFeatureSchema;
use App\Services\NFL\NflTabularFeatureSchema;
use Symfony\Component\Yaml\Yaml;

require dirname(__DIR__).'/vendor/autoload.php';

// Run after composer install --no-dev: development dependencies must not hide a missing parser.
if (! class_exists(Yaml::class)) {
    throw new RuntimeException('The production ML schema parser is unavailable.');
}

foreach ([
    ['ml/nfl/config/feature_schema_v3.yaml', NflTabularFeatureSchema::class],
    ['ml/mlb/config/feature_schema.yaml', MlbTabularFeatureSchema::class],
] as [$relative, $validator]) {
    $requestedPath = dirname(__DIR__).'/'.$relative;
    $yaml = file_get_contents($requestedPath);
    if ($yaml === false) {
        throw new RuntimeException('Unable to read the compiled ML schema.');
    }
    $mapping = Yaml::parse($yaml, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE | Yaml::PARSE_OBJECT_FOR_MAP);
    $returned = tmpfile();
    if ($returned === false) {
        throw new RuntimeException('Unable to allocate private schema smoke-test output.');
    }
    try {
        $json = json_encode($mapping, JSON_THROW_ON_ERROR);
        if (fwrite($returned, $json) !== strlen($json) || ! fflush($returned)) {
            throw new RuntimeException('Unable to write the schema smoke-test output.');
        }
        (new $validator)->assertMatches(
            $requestedPath,
            ['bytes' => strlen($yaml), 'sha256' => hash('sha256', $yaml)],
            stream_get_meta_data($returned)['uri'],
            ['bytes' => strlen($json), 'sha256' => hash('sha256', $json)],
            $mapping->schema_version,
        );
    } finally {
        fclose($returned);
    }
    echo $relative.": production schema validation passed\n";
}
