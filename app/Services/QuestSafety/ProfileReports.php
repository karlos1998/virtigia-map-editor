<?php

namespace App\Services\QuestSafety;

class ProfileReports
{
    public function append(?array $summary, array $report): array
    {
        $summary ??= ['report' => [...$report, 'issues' => [], 'metrics' => [], 'uncertainty' => [],
            'model' => [...($report['model'] ?? []), 'profiles' => [], 'levels' => []]],
            'issues' => [], 'no_completion' => [], 'incomplete' => false, 'profiles_done' => 0, 'started' => false];
        $summary['profiles_done']++;
        $summary['started'] = $summary['started'] || ($report['metrics']['states'] ?? 0) > 0;
        $summary['incomplete'] = $summary['incomplete'] || ($report['status'] ?? '') === 'incomplete';
        foreach ($report['metrics'] ?? [] as $name => $count) {
            $summary['report']['metrics'][$name] = ($summary['report']['metrics'][$name] ?? 0) + $count;
        }
        foreach (['profiles', 'levels'] as $name) {
            $summary['report']['model'][$name] = array_values(array_unique([...$summary['report']['model'][$name], ...($report['model'][$name] ?? [])]));
        }
        $summary['report']['uncertainty'] = array_values(array_unique([...$summary['report']['uncertainty'], ...$report['uncertainty']]));
        foreach ($report['issues'] as $issue) {
            if ($issue['code'] === 'no_completion') {
                $summary['no_completion'][] = ['issue' => $issue, 'level' => $report['model']['levels'][0] ?? 1,
                    'started' => ($report['metrics']['states'] ?? 0) > 0];

                continue;
            }
            $key = $issue['fingerprint'];
            if (isset($summary['issues'][$key])) {
                $summary['issues'][$key]['professions'] = array_values(array_unique([...$summary['issues'][$key]['professions'], ...($issue['professions'] ?? [])]));
                if (($issue['certainty'] ?? null) === 'suspected') {
                    $summary['issues'][$key]['certainty'] = 'suspected';
                }
            } else {
                $summary['issues'][$key] = $issue;
            }
        }

        return $summary;
    }

    public function finish(?array $summary): array
    {
        if ($summary === null) {
            throw new \LogicException('Brak wyników profili audytu.');
        }
        $report = $summary['report'];
        $report['issues'] = array_values($summary['issues']);
        if ($summary['started']) {
            $report['uncertainty'] = array_values(array_diff($report['uncertainty'], ['missing_start_route']));
        }
        $finished = ($report['metrics']['finishing_states'] ?? 0) > 0;
        foreach ($summary['no_completion'] as $failure) {
            $issue = $failure['issue'];
            $issue['assumptions'] = $report['uncertainty'];
            if ($summary['incomplete'] || $report['uncertainty'] !== []) {
                $issue['certainty'] = 'suspected';
            }
            if (! $finished) {
                $issue['professions'] = $report['model']['profiles'];
                $report['issues'][] = $issue;
                break;
            }
            if (! $failure['started']) {
                continue;
            }
            $profile = ($issue['professions'][0] ?? '?').':'.$failure['level'];
            $issue['code'] = 'profile_no_completion';
            $issue['fingerprint'] = hash('sha256', $report['quest_id'].':profile:'.$profile);
            $issue['title'] = 'Brak zakończenia dla profilu '.$profile;
            $issue['message'] = 'Inne badane profile mogą zakończyć zadanie. Ten profil nie ma drogi do końca w zbadanym grafie.';
            $report['issues'][] = $issue;
        }
        $report['status'] = $summary['incomplete'] ? 'incomplete' : ($report['uncertainty'] === [] ? 'analyzed' : 'conditional');
        $report['complete'] = $report['status'] === 'analyzed';
        $report['metrics']['profiles'] = $summary['profiles_done'];

        return $report;
    }
}
