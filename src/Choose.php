<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

/**
 * Experiments and personalizations over `POST /optimization/choose-api` (D13: one call, no mode in
 * its name; D18: no type filter). Imports nothing from the flag module.
 *
 * Every runtime failure returns [] after one log line: a caller renders its fallback, which is what
 * an unserved experience looks like anyway. Only a malformed call raises.
 *
 * @internal Reached through Intempt::choose().
 */
final class Choose
{
    private const NAME_PATTERN = '/^[a-zA-Z0-9_-]+$/D';

    /** @param \Closure(): Config $config */
    public function __construct(
        private readonly Transport $transport,
        private readonly \Closure $config,
    ) {
    }

    /**
     * @param list<string>|null $names
     * @param list<string>|null $groups
     * @return list<Choice>
     */
    public function choose(ChooseContext $context, ?array $names, ?array $groups, bool $disableExposure): array
    {
        $config = ($this->config)();
        $this->validate($context, $config, ['names' => $names, 'groups' => $groups]);

        try {
            $reply = $this->transport->post(
                $config->projectPath('/optimization/choose-api'),
                $this->request($context, $config, $names, $groups, $disableExposure),
                // A render-path read: it falls back to [] as fast as a flag read does (D19).
                $config->flagTimeout
            );
        } catch (\Throwable $e) {
            $status = $e instanceof IntemptApiException ? $e->status : null;
            $message = sprintf('[intempt] choose: request failed, returning no choices (%s)', $e->getMessage());
            if ($status === 401 || $status === 403) {
                $config->logger()->error($message);
            } else {
                $config->logger()->warning($message);
            }

            return [];
        }

        $choices = is_array($reply) ? ($reply['choices'] ?? null) : null;
        if (!is_array($choices) || !array_is_list($choices)) {
            $config->logger()->warning('[intempt] choose: reply has no choices array, returning no choices');

            return [];
        }

        $out = [];
        foreach ($choices as $row) {
            if (!is_array($row) || !is_string($row['name'] ?? null)) {
                continue;
            }
            $out[] = new Choice(
                $row['name'],
                is_string($row['group'] ?? null) ? $row['group'] : null,
                $row['body'] ?? null,
                is_int($row['experienceId'] ?? null) ? $row['experienceId'] : null,
                is_int($row['variantId'] ?? null) ? $row['variantId'] : null,
                is_string($row['reason'] ?? null) ? $row['reason'] : null,
            );
        }

        return $out;
    }

    /**
     * The flag routes' identity rule: a non-blank userId, or a profileId with a configured sourceId.
     * The service answers anything else with an error this call would turn into [], so it raises.
     *
     * @param array<string, list<mixed>|null> $lists
     */
    private function validate(ChooseContext $context, Config $config, array $lists): void
    {
        if (!Validate::present($context->userId)
            && !(Validate::present($context->profileId) && $config->sourceId !== null)) {
            throw new IntemptConfigException(
                'choose: context needs either userId, or profileId together with a sourceId configured on the client'
            );
        }
        foreach ($lists as $field => $values) {
            foreach ($values ?? [] as $value) {
                if (!is_string($value) || preg_match(self::NAME_PATTERN, $value) !== 1) {
                    throw new IntemptConfigException(sprintf(
                        'choose: %s entries must match ^[a-zA-Z0-9_-]+$, got %s',
                        $field,
                        json_encode($value)
                    ));
                }
            }
        }
    }

    /**
     * With neither names nor groups the service evaluates, and so EXPOSES, every api-channel
     * experience the person is eligible for, and spends every `once` gate: pass one of them on
     * anything that runs per request. `exposure: false` evaluates without either (CONTRACT-R2 §S4);
     * a backend that predates the field records anyway.
     *
     * @param list<string>|null $names
     * @param list<string>|null $groups
     * @return array<string, mixed>
     */
    private function request(
        ChooseContext $context,
        Config $config,
        ?array $names,
        ?array $groups,
        bool $disableExposure,
    ): array {
        return Validate::compact([
            'identification' => Validate::compact([
                'userId' => $context->userId,
                'profileId' => $context->profileId,
                'sourceId' => $config->sourceId,
            ]),
            'names' => $names === null ? null : array_values($names),
            'groups' => $groups === null ? null : array_values($groups),
            'device' => 'all',
            'sessionId' => $context->sessionId,
            'exposure' => $disableExposure ? false : null,
        ]);
    }
}
