<?php

namespace Modules\ClientMasterlist\App\Services\Enrollments;

class PlanCheckerMatcher
{
    public function matches(?string $plan, string $name): bool
    {
        $plan = strtoupper(trim((string) $plan));
        [$name, $matchBlank] = $this->parse($name);

        return $plan === '' ? $matchBlank : (str_contains($plan, $name) || str_contains($name, $plan));
    }

    public function specificity(string $name): array
    {
        [$term, $matchBlank] = $this->parse($name);
        return [mb_strlen($term), $matchBlank ? 0 : 1];
    }

    private function parse(string $name): array
    {
        $name = strtoupper(trim($name));
        $matchBlank = preg_match('/^(.+?)\s+OR\s+BLANK$/', $name, $parts) === 1;
        return [$matchBlank ? trim($parts[1]) : $name, $matchBlank];
    }
}
