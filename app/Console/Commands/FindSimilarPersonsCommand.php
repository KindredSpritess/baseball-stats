<?php

namespace App\Console\Commands;

use App\Models\Person;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\select;
use function Laravel\Prompts\confirm;

class FindSimilarPersonsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'person:find-similar {--similarity=85 : Similarity threshold (0-100)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Find persons with similar names and optionally merge them';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $similarity = (int) $this->option('similarity');
        
        if ($similarity < 0 || $similarity > 100) {
            $this->error('Similarity threshold must be between 0 and 100.');
            return 1;
        }

        $persons = Person::all();
        $threshold = $similarity / 100;
        
        $this->info("Searching for similar names (threshold: {$similarity}%)...\n");

        $groups = $this->findSimilarGroups($persons, $threshold);

        if ($groups->isEmpty()) {
            $this->info('No similar names found.');
            return 0;
        }

        $labelToIndex = [];
        $options = [];
        foreach ($groups as $index => $group) {
            $label = $this->formatGroupLabel($group, $index);
            $labelToIndex[$label] = $index;
            $options[$label] = $label;
        }

        $selectedLabels = multiselect(
            label: 'Which groups would you like to merge?',
            options: $options,
            hint: 'Use space to select, enter to confirm'
        );

        if (empty($selectedLabels)) {
            $this->info('No groups selected.');
            return 0;
        }

        $selectedGroupIndices = array_map(fn($label) => $labelToIndex[$label], $selectedLabels);

        $groupKeepers = [];
        foreach ($selectedGroupIndices as $index) {
            $group = $groups[$index];
            $keeperOptions = [];
            foreach ($group as $person) {
                $keeperOptions[$person->id] = "{$person->firstName} {$person->lastName} (ID: {$person->id}, Players: {$person->players()->count()})";
            }

            $keeperId = select(
                label: "Which person should we keep from: " . $this->formatGroupLabel($group, $index),
                options: $keeperOptions
            );
            $groupKeepers[$index] = $keeperId;
        }

        $this->info("\nSelected groups for merging:");
        foreach ($selectedGroupIndices as $index) {
            $group = $groups[$index];
            $keeperId = $groupKeepers[$index];
            foreach ($group as $person) {
                $status = $person->id === $keeperId ? ' (KEEPING)' : ' (will merge into keeper)';
                $this->line("  • {$person->firstName} {$person->lastName} (ID: {$person->id}){$status}");
            }
            $this->line('');
        }

        if (!confirm("Proceed with merging these groups?")) {
            $this->info('Merge cancelled.');
            return 0;
        }

        $this->mergeSelectedGroups($groups, $selectedGroupIndices, $groupKeepers);

        return 0;
    }

    /**
     * Find groups of similar persons
     */
    private function findSimilarGroups(Collection $persons, float $threshold): Collection
    {
        $groups = collect();
        $processed = collect();

        foreach ($persons as $person) {
            if ($processed->contains($person->id)) {
                continue;
            }

            $group = collect([$person]);
            $personName = $this->normalizeName($person);

            foreach ($persons as $other) {
                if ($person->id === $other->id || $processed->contains($other->id)) {
                    continue;
                }

                $otherName = $this->normalizeName($other);
                $similarity = $this->calculateSimilarity($personName, $otherName);

                if ($similarity >= $threshold) {
                    $group->push($other);
                    $processed->push($other->id);
                }
            }

            if ($group->count() > 1) {
                $groups->push($group);
                $processed->push($person->id);
            }
        }

        return $groups;
    }

    /**
     * Normalize a person's name for comparison
     */
    private function normalizeName(Person $person): string
    {
        return strtolower(trim("{$person->firstName} {$person->lastName}"));
    }

    /**
     * Calculate similarity between two strings using Levenshtein distance
     */
    private function calculateSimilarity(string $str1, string $str2): float
    {
        $len1 = strlen($str1);
        $len2 = strlen($str2);
        $maxLen = max($len1, $len2);

        if ($maxLen === 0) {
            return 1.0;
        }

        $distance = levenshtein($str1, $str2);
        
        return 1 - ($distance / $maxLen);
    }

    /**
     * Display similar groups
     */
    private function displaySimilarGroups(Collection $groups): void
    {
        foreach ($groups as $index => $group) {
            $this->line("\n<fg=cyan>Group " . ($index + 1) . ":</>");
            
            foreach ($group as $person) {
                $playerCount = $person->players()->count();
                $this->line("  <fg=yellow>ID {$person->id}:</> {$person->firstName} {$person->lastName} (Players: {$playerCount})");
            }
        }
    }

    /**
     * Format group label for display
     */
    private function formatGroupLabel(Collection $group, int $index): string
    {
        $names = $group->map(fn($person) => "{$person->firstName} {$person->lastName}")->join(', ');
        return $names;
    }

    /**
     * Interactively merge selected groups
     */
    private function mergeSelectedGroups(Collection $groups, array $selectedGroupIndices, array $groupKeepers): void
    {
        foreach ($selectedGroupIndices as $index) {
            $group = $groups[$index];
            $keeperId = $groupKeepers[$index];
            $keepPerson = $group->firstWhere('id', $keeperId);

            foreach ($group as $person) {
                if ($person->id !== $keeperId) {
                    $this->call('person:merge', [
                        '--force' => true,
                        'source_id' => $keepPerson->id,
                        'target_id' => $person->id,
                    ]);
                }
            }
        }

        $this->info("\n<fg=green>Merge process completed!</>");
    }
}
