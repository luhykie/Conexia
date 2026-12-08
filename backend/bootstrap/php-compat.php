<?php

if (! function_exists('mb_split')) {
    function mb_split(string $pattern, string $string, ?int $limit = -1): array|false
    {
        $parts = preg_split('/'.$pattern.'/u', $string, $limit);

        return $parts === false ? false : $parts;
    }
}
