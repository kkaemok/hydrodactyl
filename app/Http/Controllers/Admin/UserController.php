<?php

namespace Pterodactyl\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Pterodactyl\Models\User;
use Pterodactyl\Models\Model;
use Illuminate\Support\Collection;
use Spatie\QueryBuilder\QueryBuilder;
use Spatie\QueryBuilder\AllowedFilter;
use Pterodactyl\Http\Controllers\Controller;

class UserController extends Controller
{
    /**
     * Get a JSON response of users on the system. Used by the admin interface
     * for server owner autocomplete.
     */
    public function json(Request $request): Model|Collection
    {
        $users = QueryBuilder::for(User::query())->allowedFilters([
            'email',
            AllowedFilter::callback('search', function ($query, $value) {
                $term = trim(is_array($value) ? implode(',', $value) : (string) $value);
                $query->where(fn ($query) => $query
                    ->where('username', 'like', "%{$term}%")
                    ->orWhere('email', 'like', "%{$term}%")
                    ->orWhere('name_first', 'like', "%{$term}%")
                    ->orWhere('name_last', 'like', "%{$term}%")
                    ->orWhereRaw("CONCAT_WS(' ', name_first, name_last) LIKE ?", ["%{$term}%"]));
            }),
        ])->paginate(25);

        // Handle single user requests.
        if ($request->query('user_id')) {
            $user = User::query()->findOrFail($request->input('user_id'));
            $user->md5 = md5(strtolower($user->email));

            return $user;
        }

        return $users->map(function ($item) {
            $item->md5 = md5(strtolower($item->email));

            return $item;
        });
    }
}
