<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Services\MyDay;
use App\Support\AuthScope;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * My Day: the salesperson's plan for today, from their own open leads. Admins, managers and
 * team heads can also open a team member's day (?user=ID) to see what is on their plate.
 */
class MyDayController extends Controller
{
    public function index(Request $request, MyDay $myDay): View
    {
        $me = $request->user();
        $canPickOthers = AuthScope::isAdminOrManager() || Team::headedBy($me->id)->exists();
        $people = $canPickOthers ? AuthScope::usersForDropdown() : collect([$me]);

        $person = $me;
        if ($canPickOthers && $request->filled('user')) {
            $person = $people->firstWhere('id', (int) $request->query('user')) ?? abort(403);
        }

        $day = $myDay->build($person->id);

        return view('admin.my-day', [
            'day' => $day,
            'person' => $person,
            'isMe' => $person->id === $me->id,
            'people' => $canPickOthers ? $people : collect(),
        ]);
    }
}
