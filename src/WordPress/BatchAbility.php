<?php declare(strict_types=1);

namespace Taxmod\WordPress;

use Taxmod\Core\Service\AbilityBatch;

/**
 * Ability `taxmod/batch`: several read-only abilities of any plugin in one request, for a connector on a rate-limited host.
 *
 * Each inner call goes through {@see \WP_Ability::execute()}, so its own input check and permission hold exactly as
 * when it is called alone; the batch adds no right. Which ability reads is what it declares itself
 * (`annotations.readonly`), never a list kept here.
 *
 * @see src/Core/Service/AbilityBatch.php
 */
final class BatchAbility
{
    public const NAME = 'taxmod/batch';

    public function register(): void
    {
        wp_register_ability(self::NAME, [
            'label'               => __('Run several read abilities at once', 'taxmod'),
            'description'         => __('Runs up to 20 read-only abilities (of any plugin, e.g. taxmod/query, taxmod/read-node, taxmod/referrers, or one of a module) one after another in this one request and answers per call: index, ability, ok, result or error. Each call keeps its own input check and permission. Abilities that write are refused (call them alone). Calls that would start after about 40 s are listed in not_run, to be sent again. stop_on_error leaves the rest not run after the first error.', 'taxmod'),
            'category'            => ModelAbilities::CATEGORY,
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'calls' => [
                        'type'     => 'array',
                        'minItems' => 1,
                        'maxItems' => AbilityBatch::MAX_CALLS,
                        'items'    => [
                            'type'       => 'object',
                            'properties' => [
                                'ability' => ['type' => 'string', 'description' => __('e.g. taxmod/query', 'taxmod')],
                                'input'   => ['description' => __('The input that ability takes on its own.', 'taxmod')],
                            ],
                            'required'   => ['ability'],
                        ],
                    ],
                    'stop_on_error' => ['type' => 'boolean', 'default' => false],
                ],
                'required'   => ['calls'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null): array|\WP_Error => $this->execute(is_array($input) ? $input : []),
            'permission_callback' => static fn (mixed $input = null): bool => current_user_can(Rights::VIEW),
            'meta'                => ['show_in_rest' => true, 'public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|\WP_Error
     */
    private function execute(array $input): array|\WP_Error
    {
        $batch = new AbilityBatch(
            self::NAME,
            static function (string $name): ?bool {
                $ability = wp_get_ability($name);
                if (!$ability instanceof \WP_Ability) {
                    return null;
                }
                $meta = $ability->get_meta();

                return ($meta['annotations']['readonly'] ?? false) === true;
            },
            static function (string $name, mixed $input): array {
                // mixed: each ability has its own input shape, checked by that ability.
                try {
                    $answer = wp_get_ability($name)?->execute($input);
                } catch (\Throwable $e) {
                    return ['ok' => false, 'value' => $e->getMessage()];
                }

                return $answer instanceof \WP_Error
                    ? ['ok' => false, 'value' => $answer->get_error_code() . ': ' . $answer->get_error_message()]
                    : ['ok' => true, 'value' => $answer];
            },
            static fn (): float => microtime(true),
        );

        try {
            return $batch->run(is_array($input['calls'] ?? null) ? $input['calls'] : [], ($input['stop_on_error'] ?? false) === true);
        } catch (\InvalidArgumentException $e) {
            return new \WP_Error('taxmod_batch_too_long', $e->getMessage());
        }
    }
}
