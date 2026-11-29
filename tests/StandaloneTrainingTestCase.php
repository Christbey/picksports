<?php

namespace Tests;

abstract class StandaloneTrainingTestCase extends StandaloneDatabaseTestCase
{
    protected function resetStandaloneTrainingDatabase(): void
    {
        $this->resetStandaloneDatabase();
    }
}
