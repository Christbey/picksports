<?php

namespace App\Actions\ESPN\CBB;

use App\Actions\ESPN\AbstractCollegeSyncTeams;
use App\Actions\ESPN\Concerns\ResolvesCollegeBasketballMembership;
use App\DataTransferObjects\ESPN\CollegeTeamData;
use App\Models\CBB\Team;

class SyncTeams extends AbstractCollegeSyncTeams
{
    use ResolvesCollegeBasketballMembership;

    protected const TEAM_MODEL_CLASS = Team::class;

    protected const TEAM_DTO_CLASS = CollegeTeamData::class;

    protected const SPORT_LABEL = 'CBB';

    protected const CONFERENCE_API_BASE_URL = 'https://sports.core.api.espn.com/v2/sports/basketball/leagues/mens-college-basketball/groups';
}
