<?php

namespace OpenSoutheners\LaravelScim\Http\Resources;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Resources\Json\PaginatedResourceResponse;

class ScimPaginatedResourceResponse extends PaginatedResourceResponse
{
    /**
     * Add the pagination information to the response.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    protected function paginationInformation($request)
    {
        $paginated = $this->resource->resource->toArray();

        $defaults = [
            'totalResults' => $this->resource->resource instanceof LengthAwarePaginator ? $this->resource->resource->total() : count($paginated['data']),
            'itemsPerPage' => count($paginated['data']),
            'startIndex' => $this->resource->resource instanceof LengthAwarePaginator
                ? ($this->resource->resource->getOptions()['scimStartIndex'] ?? $paginated['from'] ?? 1)
                : ($paginated['from'] ?? 1),
        ];

        if (method_exists($this->resource, 'paginationInformation') ||
            $this->resource->hasMacro('paginationInformation')) {
            return $this->resource->paginationInformation($request, $paginated, $defaults);
        }

        return $defaults;
    }
}
