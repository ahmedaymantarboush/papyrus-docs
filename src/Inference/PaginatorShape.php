<?php

namespace AhmedTarboush\PapyrusDocs\Inference;

use AhmedTarboush\PapyrusDocs\Responses\Shape;

/**
 * PaginatorShape — the data/links/meta envelope Laravel's paginators serialize.
 */
class PaginatorShape
{
    public const LENGTH_AWARE = 'length';
    public const SIMPLE       = 'simple';
    public const CURSOR       = 'cursor';

    public static function for(Shape $item, string $type = self::LENGTH_AWARE): Shape
    {
        $links = Shape::object([
            'first' => Shape::scalar(Shape::STRING, ['nullable' => true]),
            'last'  => Shape::scalar(Shape::STRING, ['nullable' => true]),
            'prev'  => Shape::scalar(Shape::STRING, ['nullable' => true]),
            'next'  => Shape::scalar(Shape::STRING, ['nullable' => true]),
        ]);

        $meta = match ($type) {
            self::CURSOR => Shape::object([
                'path'        => Shape::scalar(Shape::STRING),
                'per_page'    => Shape::scalar(Shape::INTEGER),
                'next_cursor' => Shape::scalar(Shape::STRING, ['nullable' => true]),
                'prev_cursor' => Shape::scalar(Shape::STRING, ['nullable' => true]),
            ]),
            self::SIMPLE => Shape::object([
                'current_page' => Shape::scalar(Shape::INTEGER),
                'from'         => Shape::scalar(Shape::INTEGER, ['nullable' => true]),
                'path'         => Shape::scalar(Shape::STRING),
                'per_page'     => Shape::scalar(Shape::INTEGER),
                'to'           => Shape::scalar(Shape::INTEGER, ['nullable' => true]),
            ]),
            default => Shape::object([
                'current_page' => Shape::scalar(Shape::INTEGER),
                'from'         => Shape::scalar(Shape::INTEGER, ['nullable' => true]),
                'last_page'    => Shape::scalar(Shape::INTEGER),
                'links'        => Shape::arrayOf(Shape::object([
                    'url'    => Shape::scalar(Shape::STRING, ['nullable' => true]),
                    'label'  => Shape::scalar(Shape::STRING),
                    'active' => Shape::scalar(Shape::BOOLEAN),
                ])),
                'path'         => Shape::scalar(Shape::STRING),
                'per_page'     => Shape::scalar(Shape::INTEGER),
                'to'           => Shape::scalar(Shape::INTEGER, ['nullable' => true]),
                'total'        => Shape::scalar(Shape::INTEGER),
            ]),
        };

        return Shape::object([
            'data'  => Shape::arrayOf($item),
            'links' => $links,
            'meta'  => $meta,
        ]);
    }
}
