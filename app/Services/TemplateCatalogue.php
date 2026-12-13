<?php

namespace App\Services;

/**
 * The workbook templates: blueprints in resources/templates, one file each, grouped for the page. See
 * WorkbookBuilder for what a blueprint holds.
 *
 * Every blueprint carries the template standard (T1) under `standard`: version, status, owner, when it was reviewed
 * and when it is due again, its jurisdiction, QA status, the InfoDot processes and journey stages it serves, an optional
 * notice shown with it, and whether it holds sample data (never). Only published blueprints are offered or built:
 * find(), published() and grouped() leave the others out, and all() is for checking them.
 */
class TemplateCatalogue
{
    public const GROUPS = ['Business', 'People', 'Projects', 'Operations', 'Mining', 'Personal'];

    public const PUBLISHED = 'published';

    /** What the standard holds, in order. */
    public const STANDARD = ['version', 'status', 'owner', 'reviewed_on', 'review_due_on', 'jurisdiction', 'qa_status', 'processes', 'stages', 'notice', 'sample_data'];

    public const JURISDICTIONS = ['ZA' => 'South Africa', 'any' => 'Any country'];

    public const STAGES = ['start', 'manage', 'grow'];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $all = null;

    /** @param  string|null  $directory  where the blueprints are; resources/templates unless a test says otherwise */
    public function __construct(private ?string $directory = null) {}

    /**
     * Every blueprint, published or not.
     *
     * @return array<string, array<string, mixed>> by key
     */
    public function all(): array
    {
        if ($this->all === null) {
            $this->all = [];
            foreach (glob(($this->directory ?? resource_path('templates')).'/*.php') ?: [] as $file) {
                $template = require $file;
                $this->all[$template['key']] = $template;
            }
            ksort($this->all);
        }

        return $this->all;
    }

    /**
     * The blueprints that may be offered and built.
     *
     * @return array<string, array<string, mixed>> by key
     */
    public function published(): array
    {
        return array_filter($this->all(), fn (array $template) => ($template['standard']['status'] ?? null) === self::PUBLISHED);
    }

    /**
     * "For your business" (connected template library): published blueprints whose standard serves the journey stage, those
     * made for that stage alone first, then by title.
     *
     * @return list<array<string, mixed>>
     */
    public function forStage(string $stage, int $limit = 3): array
    {
        $found = array_values(array_filter($this->published(), fn (array $template) => in_array($stage, (array) ($template['standard']['stages'] ?? []), true)));

        usort($found, fn (array $a, array $b) => [count((array) $a['standard']['stages']), (string) $a['title']] <=> [count((array) $b['standard']['stages']), (string) $b['title']]);

        return array_slice($found, 0, $limit);
    }

    /**
     * A published blueprint by its key.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $key): ?array
    {
        return $this->published()[$key] ?? null;
    }

    /**
     * @return array<string, list<array<string, mixed>>> in the page's order
     */
    public function grouped(): array
    {
        $groups = array_fill_keys(self::GROUPS, []);
        foreach ($this->published() as $template) {
            $groups[$template['group']][] = $template;
        }

        return array_filter($groups);
    }
}
