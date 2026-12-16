<?php

namespace App\Http\Resources;

use App\Models\TournamentType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TournamentTypeResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $ruleConfig = $this->extractMatchRuleConfig($this->match_rules);

        return [
            'id' => $this->id,
            'tournament_id' => $this->tournament_id,
            'format' => $this->format,
            'format_label' => $this->format_label,
            'has_resurrection_bracket' => (bool) ($this->has_resurrection_bracket ?? ($this->format_specific_config[0]['has_resurrection_bracket'] ?? false)),
            'main_bracket_name' => $this->main_bracket_name ?? ($this->format_specific_config[0]['main_bracket_name'] ?? 'Giải chính'),
            'sub_bracket_name' => $this->sub_bracket_name ?? ($this->format_specific_config[0]['sub_bracket_name'] ?? 'Giải Tái sinh'),
            'num_legs' => $this->num_legs,
            'num_legs_label' => $this->num_legs_label,
            'match_rules' => $this->normalizeMatchRules($this->match_rules),
            'scoring_type' => $this->resource->getScoringType(),
            'stage_points' => is_array($ruleConfig['stage_points'] ?? null)
                ? array_values($ruleConfig['stage_points'])
                : [],
            'rules' => $this->rules,
            'rules_file_path' => $this->rules_file_path ? asset('storage/' . $this->rules_file_path) : null,
            'format_specific_config' => $this->normalizeFormatSpecificConfig($this->format_specific_config),
            'total_matches' => $this->total_matches,
            'total_teams' => $this->total_teams,
            'total_matches_per_team' => $this->total_matches_per_team,
            'groups_arranged' => (int) $this->format !== TournamentType::FORMAT_MIXED
                || $this->resource->matches()->whereNotNull('group_id')->exists(),
            'groups' => $this->whenLoaded('groups', function () {
                return $this->groups->map(fn ($g) => [
                    'id' => $g->id,
                    'name' => $g->name,
                ]);
            }),
        ];
    }

    private function extractMatchRuleConfig($rules): array
    {
        if (!is_array($rules) || empty($rules)) {
            return [];
        }
        $first = (isset($rules[0]) && is_array($rules[0])) ? $rules[0] : [];
        $topLevel = array_filter($rules, fn ($key) => !is_int($key), ARRAY_FILTER_USE_KEY);

        return array_merge($first, $topLevel);
    }

    private function normalizeMatchRules($rules): array
    {
        $item = $this->extractMatchRuleConfig($rules);
        unset($item['scoring_type']);
        if (empty($item)) {
            return [];
        }

        return [$item];
    }

    private function normalizeFormatSpecificConfig($config)
    {
        if (!is_array($config)) {
            return [];
        }
        if (isset($config[0])) {
            return $config;
        }

        return [$config];
    }
}
