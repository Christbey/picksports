<?php

use App\Http\Resources\Sports\AbstractPredictionResource;
use App\Models\CanonicalPrediction;
use App\Models\User;
use App\Services\Predictions\LivePredictionStore;
use App\Services\Predictions\PredictionResourcePreparer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\StandaloneEloTestCase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

// These real producer entry points require an actual fresh connection, as their queued jobs do.
// Keep their paths and identities; never unwind a test wrapper to simulate transaction ownership.
$standaloneProducerFiles = [
    'Feature/CBB/BookmakerSpreadTest.php',
    'Feature/CBB/CbbOddsIdentityCommitTest.php',
    'Feature/CBB/CbbSecondaryIdentityRepairTest.php',
    'Feature/CBB/CbbEvaluationIdentityAdjudicationTest.php',
    'Feature/CFB/CfbFinalTeamRepairTest.php',
    'Feature/CFB/CfbPlayerCreditOperatorTest.php',
    'Feature/NBA/CanonicalPredictionReportsTest.php',
    'Feature/CBB/CanonicalPredictionReportsTest.php',
    'Feature/WNBA/CanonicalPredictionReportsTest.php',
    'Feature/WNBA/CanonicalCutoverCurrentEvaluationTest.php',
    // Real effective-credit producers own their outer transaction on both engines.
    'Feature/CFB/CfbOfficialPlayerCreditRepairTest.php',
    'Feature/CFB/CfbPlayerCreditInspectionTest.php',
    'Feature/CFB/CfbPlayerCreditReadinessTest.php',
    'Feature/CFB/CfbPlayerCreditSourceAdmissionTest.php',
    'Feature/CFB/CfbScheduleClockObservationTest.php',
    'Feature/CFB/CfbPregameMetadataTest.php',
    'Feature/CFB/PlayerPropsPipelineTest.php',
    'Feature/CFB/CalculateTeamMetricsTest.php',
    // Reader fixtures below invoke the real synthetic-observation producer.
    'Feature/CFB/CfbMetadataHorizonRecoveryTest.php',
    'Feature/DashboardBoardSelectionTest.php',
    'Feature/Sports/LivePredictionRetirementTest.php',
    'Feature/NFL/TrainingTimestampRepairTest.php',
    'Feature/NFL/CanonicalTrainingLineageRegistrationTest.php',
    'Feature/Sports/GameResourceContractTest.php',
    'Feature/Api/V2/GameObservedStartContractTest.php',
    'Feature/Api/V2/SportPredictionEndpointContractTest.php',
    'Feature/Api/V2/SportGameEndpointContractTest.php',
    'Feature/Predictions/SnapshotStoredClockIntegrityTest.php',
    'Feature/Predictions/PlayerPropCorrectionTest.php',
];
$featureFiles = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/Feature', FilesystemIterator::SKIP_DOTS)) as $featureFile) {
    if ($featureFile->isFile() && str_ends_with($featureFile->getFilename(), 'Test.php')) {
        $relative = substr($featureFile->getPathname(), strlen(__DIR__) + 1);
        if (! in_array($relative, $standaloneProducerFiles, true)) {
            $featureFiles[] = $relative;
        }
    }
}
sort($featureFiles);
pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in(...$featureFiles);
pest()->extend(StandaloneEloTestCase::class)->in(...$standaloneProducerFiles);

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * Resolve a legacy sport prediction resource through its production preparer.
 *
 * @param  class-string<AbstractPredictionResource>  $resourceClass
 * @return array<string, mixed>
 */
function resolvePreparedPredictionResource(
    string $resourceClass,
    Model $prediction,
    string $sport,
    Request $request,
): array {
    $user = $request->user();
    app(PredictionResourcePreparer::class)->prepareOne(
        $prediction,
        $sport,
        $user instanceof User ? $user : null,
    );

    return $resourceClass::make($prediction)->toArray($request);
}

/** Read live output independently of historical mutable prediction columns. */
function livePredictionFor(Model $prediction): object
{
    $sport = $prediction instanceof CanonicalPrediction ? $prediction->sport : explode('_', $prediction->getTable())[0];

    return (object) app(LivePredictionStore::class)->forPrediction($prediction, $sport);
}

/** Seed a captured live projection for resource/validation fixtures. */
function seedLivePrediction(Model $prediction): void
{
    $store = app(LivePredictionStore::class);
    $game = $prediction->getRelationValue('game');
    $fields = [];
    foreach (array_keys(LivePredictionStore::EMPTY_FIELDS) as $key) {
        if ($key !== 'live_updated_at') {
            $value = $prediction->getAttribute($key);
            $fields[$key] = is_numeric($value) ? $value + 0 : null;
        }
    }
    $store->record($game, $store->baseline($game), $fields, 'live', 'resource-fixture', $prediction->getAttribute('live_updated_at') ?? now());
}
