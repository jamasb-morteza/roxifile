<?php

namespace App\Domains\Files\Data;

/** Shared traversal for validated condition trees. */
final class FileConditionTree
{
    public const MAX_NODES = 20;

    public const MAX_GROUP_DEPTH = 3;

    public static function mapLeaves(array $nodes, callable $transform): array
    {
        return array_map(function (array $node) use ($transform): array {
            if (array_key_exists('conditions', $node)) {
                $node['conditions'] = self::mapLeaves($node['conditions'], $transform);

                return $node;
            }

            return $transform($node);
        }, $nodes);
    }

    public static function leaves(array $nodes): array
    {
        $leaves = [];
        foreach ($nodes as $node) {
            if (array_key_exists('conditions', $node)) {
                $leaves = [...$leaves, ...self::leaves($node['conditions'])];
            } else {
                $leaves[] = $node;
            }
        }

        return $leaves;
    }
}
