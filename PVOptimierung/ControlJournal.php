<?php

declare(strict_types=1);

namespace PVOptimization;

final class ControlJournal
{
    private const RETENTION = 30 * 86400;
    private const MAX_ENTRIES = 500;
    private const FEEDBACK_TIMEOUT = 90;

    private array $events;
    private array $latest;
    private array $open;
    private int $sequence;

    public function __construct(array $data, private readonly int $now)
    {
        $this->events = $data['events'] ?? [];
        $this->latest = $data['latest'] ?? [];
        $this->open = $data['open'] ?? [];
        $this->sequence = $data['sequence'] ?? 0;
    }

    public function plan(string $key, array $entry): void
    {
        $id = $this->latest[$key] ?? null;
        $previous = $this->events[$id] ?? null;
        if ($previous !== null && $previous['end'] === null && $previous['window']['start'] === $entry['window']['start']
            && $previous['window']['end'] === $entry['window']['end']) {
            return;
        }
        $this->add($key, $entry, [], 'planned', true);
    }

    public function command(string $key, array $entry, array $expected, bool $accepted, bool $ongoing): void
    {
        $id = $this->latest[$key] ?? null;
        $previous = $this->events[$id] ?? null;
        $sameCommand = $previous !== null && $previous['action'] === $entry['action'] && $previous['expected'] === $expected;
        if ($sameCommand && ($previous['end'] === null || ((!$ongoing || $previous['status'] !== 'confirmed')
            && $this->now - $previous['end'] <= self::FEEDBACK_TIMEOUT))) {
            if ($accepted && $previous['status'] === 'rejected') {
                $this->close($key, true);
                $this->events[$id]['status'] = 'sent';
                $this->events[$id]['sentAt'] = $this->now;
                unset($this->events[$id]['error']);
                if ($ongoing) {
                    $this->events[$id]['end'] = null;
                    $this->open[$key] = $id;
                }
            }
            return;
        }
        $this->add($key, $entry, $expected, $accepted ? 'sent' : 'rejected', $ongoing && $accepted);
    }

    private function add(string $key, array $entry, array $expected, string $status, bool $ongoing): void
    {
        $previous = $this->latest[$key] ?? null;
        if ($status !== 'rejected') {
            $this->close($key, true);
        }
        if (($this->events[$previous]['status'] ?? null) === 'sent' && ($this->open[$key] ?? null) !== $previous) {
            $this->events[$previous]['status'] = 'superseded';
        }
        $id = ++$this->sequence;
        $this->latest[$key] = $id;
        $this->events[$id] = $entry + [
            'id' => $id, 'start' => $this->now, 'end' => $ongoing ? null : $this->now,
            'status' => $status, 'sentAt' => $this->now, 'expected' => $expected,
        ];
        if ($ongoing) {
            $this->open[$key] = $id;
        }
    }

    private function close(string $key, bool $replacement = false): void
    {
        $id = $this->open[$key] ?? null;
        if (isset($this->events[$id])) {
            $this->events[$id]['end'] = $this->now;
            if ($this->events[$id]['status'] === 'sent' && ($replacement || ($this->latest[$key] ?? null) !== $id)) {
                $this->events[$id]['status'] = 'superseded';
            }
        }
        unset($this->open[$key]);
    }

    public function update(array $active, callable $read): void
    {
        foreach ($this->open as $key => $id) {
            if (!isset($active[$key])) {
                $this->close($key);
            } elseif (isset($active[$key]['watts']) && !isset($this->events[$id]['measured'])
                && $this->now > $this->events[$id]['start'] && ($active[$key]['watts'] * ($this->events[$id]['direction'] ?? 1)) > 0) {
                $this->events[$id]['measured'] = $active[$key]['watts'];
                $this->events[$id]['measuredAt'] = $this->now;
            }
        }
        foreach (array_unique([...array_values($this->latest), ...array_values($this->open)]) as $id) {
            $event = &$this->events[$id];
            if ($event['status'] === 'sent' || ($event['status'] === 'unconfirmed' && $event['end'] === null)) {
                $matches = true;
                foreach ($event['expected'] as $variable => $wanted) {
                    $value = $read($variable);
                    if (is_bool($wanted) ? $value !== $wanted : !is_numeric($value) || abs((float) $value - $wanted) >= 0.000001) {
                        $matches = false;
                        break;
                    }
                }
                if ($matches) {
                    $event['status'] = 'confirmed';
                    $event['feedbackAt'] = $this->now;
                } elseif ($this->now - $event['sentAt'] >= self::FEEDBACK_TIMEOUT) {
                    $event['status'] = 'unconfirmed';
                }
            }
            unset($event);
        }
        $cutoff = $this->now - self::RETENTION;
        $this->events = array_filter($this->events, static fn(array $event): bool => ($event['end'] ?? PHP_INT_MAX) >= $cutoff);
        if (count($this->events) > self::MAX_ENTRIES) {
            $activeEvents = array_filter($this->events, static fn(array $event): bool => $event['end'] === null);
            $closed = array_diff_key($this->events, $activeEvents);
            $remaining = max(0, self::MAX_ENTRIES - count($activeEvents));
            $this->events = ($remaining > 0 ? array_slice($closed, -$remaining, null, true) : []) + $activeEvents;
            ksort($this->events);
        }
        $this->latest = array_filter($this->latest, fn(int $id): bool => isset($this->events[$id]));
        $this->open = array_filter($this->open, fn(int $id): bool => isset($this->events[$id]));
    }

    public function data(): array
    {
        return ['events' => $this->events, 'latest' => $this->latest, 'open' => $this->open, 'sequence' => $this->sequence];
    }

    public function entries(): array
    {
        return array_map(static function (array $event): array {
            unset($event['expected'], $event['sentAt'], $event['direction']);
            return $event;
        }, array_values(array_reverse($this->events, true)));
    }
}
