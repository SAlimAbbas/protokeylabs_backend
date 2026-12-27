<?php

namespace App\Models\Concerns;

trait ReleasesUniqueOnSoftDelete
{
    public static function bootReleasesUniqueOnSoftDelete(): void
    {
        static::deleting(function ($model) {
            if (method_exists($model, 'isForceDeleting') && $model->isForceDeleting()) {
                return;
            }

            $columns = property_exists($model, 'softDeleteUniqueColumns')
                ? $model->softDeleteUniqueColumns
                : [];

            if (empty($columns)) {
                return;
            }

            $suffix = '__del_' . $model->getKey() . '_' . time();
            $updates = [];

            foreach ($columns as $col => $maxLen) {
                $val = (string) ($model->{$col} ?? '');
                if ($val !== '' && !str_contains($val, '__del_')) {
                    $keep = max(1, (int) $maxLen - strlen($suffix));
                    $released = mb_substr($val, 0, $keep) . $suffix;
                    $model->{$col} = $released;
                    $updates[$col] = $released;
                }
            }

            if (!empty($updates)) {
                $model->newQueryWithoutScopes()
                    ->where($model->getKeyName(), $model->getKey())
                    ->update($updates);
            }
        });
    }
}
