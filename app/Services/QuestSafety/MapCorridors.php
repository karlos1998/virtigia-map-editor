<?php

namespace App\Services\QuestSafety;

class MapCorridors
{
    /** A side room/cycle can still bypass an NPC wall by returning to another region of the same map. */
    public function bypasses(array $graph, array $selected, array $doors, callable $region): array
    {
        $components = $members = [];
        foreach (array_keys($graph) as $root) {
            if (isset($selected[$root]) || isset($components[$root])) {
                continue;
            }
            $queue = [$root];
            $components[$root] = $root;
            for ($i = 0; $i < count($queue); $i++) {
                $members[$root][$queue[$i]] = true;
                foreach (array_keys($graph[$queue[$i]] ?? []) as $next) {
                    if (! isset($selected[$next]) && ! isset($components[$next])) {
                        $components[$next] = $root;
                        $queue[] = $next;
                    }
                }
            }
        }
        $ports = [];
        foreach ($doors as $door) {
            if (isset($selected[$door['map_id']], $components[$door['go_map_id']])) {
                $ports[$components[$door['go_map_id']]][$door['map_id']][$door['x'].':'.$door['y']] = ['map_id' => $door['map_id'], 'x' => $door['x'], 'y' => $door['y']];
            }
            if (isset($selected[$door['go_map_id']], $components[$door['map_id']])) {
                $ports[$components[$door['map_id']]][$door['go_map_id']][$door['go_x'].':'.$door['go_y']] = ['map_id' => $door['go_map_id'], 'x' => $door['go_x'], 'y' => $door['go_y']];
            }
        }
        $include = [];
        foreach ($ports as $component => $maps) {
            foreach ($maps as $points) {
                if (count($points) < 2) {
                    continue;
                }
                $regions = [];
                foreach ($points as $point) {
                    $key = $region($point);
                    $regions[$key ?? 'unknown'] = true;
                }
                if (count($regions) > 1 || isset($regions['unknown'])) {
                    $include += $members[$component];
                }
            }
        }

        return $include;
    }

    /** Maps on any simple undirected path between terminals; retain alternate routes, prune dangling branches/cycles. */
    public function select(array $graph, array $terminals): array
    {
        $time = 0;
        $discovery = $low = $stack = $blocks = [];
        $visit = function (int $at, ?int $parent = null) use (&$visit, &$time, &$discovery, &$low, &$stack, &$blocks, $graph): void {
            $discovery[$at] = $low[$at] = ++$time;
            foreach (array_keys($graph[$at] ?? []) as $next) {
                if (! isset($discovery[$next])) {
                    $stack[] = [$at, $next];
                    $visit($next, $at);
                    $low[$at] = min($low[$at], $low[$next]);
                    if ($low[$next] >= $discovery[$at]) {
                        $block = [];
                        do {
                            $edge = array_pop($stack);
                            $block[$edge[0]] = $block[$edge[1]] = true;
                        } while ($edge !== [$at, $next]);
                        $blocks[] = $block;
                    }
                } elseif ($next !== $parent && $discovery[$next] < $discovery[$at]) {
                    $stack[] = [$at, $next];
                    $low[$at] = min($low[$at], $discovery[$next]);
                }
            }
        };
        foreach (array_keys($graph) as $map) {
            if (! isset($discovery[$map])) {
                $visit($map);
            }
        }
        $tree = [];
        foreach ($blocks as $id => $maps) {
            foreach (array_keys($maps) as $map) {
                $tree['b:'.$id]['m:'.$map] = true;
                $tree['m:'.$map]['b:'.$id] = true;
            }
        }
        $queue = [];
        foreach ($tree as $key => $neighbors) {
            if (count($neighbors) <= 1 && ! isset($terminals[$key])) {
                $queue[] = $key;
            }
        }
        for ($i = 0; $i < count($queue); $i++) {
            $key = $queue[$i];
            foreach (array_keys($tree[$key] ?? []) as $neighbor) {
                unset($tree[$neighbor][$key]);
                if (count($tree[$neighbor]) === 1 && ! isset($terminals[$neighbor])) {
                    $queue[] = $neighbor;
                }
            }
            unset($tree[$key]);
        }
        $selected = [];
        foreach (array_keys($terminals) as $key) {
            $selected[(int) substr($key, 2)] = true;
        }
        foreach (array_keys($tree) as $key) {
            if (str_starts_with($key, 'b:')) {
                $selected += $blocks[(int) substr($key, 2)];
            }
        }

        return $selected;
    }
}
