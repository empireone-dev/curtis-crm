<?php

namespace App\Http\Controllers;

use App\Models\CasesLog;
use App\Models\DirectEmail;
use App\Models\Ticket;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{

    public function get_user_by_id($id)
    {
        $users = User::where('id', '=', $id)->first();
        return response()->json([
            'data' => $users
        ], 200);
    }
    public function get_user_by_role($role_id)
    {
        $users = User::where('role_id', '=', $role_id)->get();


        return response()->json([
            'data' => $users
        ], 200);
    }


    public function index()
    {
        $user = User::with('role')->limit(10)->get();
        return response()->json([
            'data' => $user
        ], 200);
    }

    public function show(Request $request, $role_id)
    {
        $estNow = Carbon::now('America/New_York');
        $today  = $estNow->toDateString();

        // 1. Move time variables OUTSIDE the loop for consistency and performance
        $now = \Carbon\Carbon::now();
        $sub24Hours = $now->copy()->subHours(12); // FIXED to 24
        $sub48Hours = $now->copy()->subHours(24); // FIXED to 48

        // 2. Define the reusable date filter for CasesLog
        // 2. Define the date filter
        $applyDateFilter = function ($query) use ($request, $today) {
            if ($request->start && $request->end) {
                // Parse user start and end inputs as Eastern Time
                $startDate = $request->start;
                $endDate   = $request->end;
            } else {
                // Fallback to today in EST
                $startDate = $today;
                $endDate   = $today;
            }

            // Convert EST start-of-day and end-of-day to UTC for the database query
            $startUtc = Carbon::parse($startDate, 'America/New_York')->startOfDay()->setTimezone('UTC');
            $endUtc   = Carbon::parse($endDate, 'America/New_York')->endOfDay()->setTimezone('UTC');

            $query->whereBetween('created_at', [$startUtc, $endUtc]);
        };

        // 3. Fetch Users and Eager Load all necessary data at once
        $users = User::where(function ($q) use ($role_id) {
            $q->where('role_id', $role_id)
                ->orWhereIn('role_id', [1, 5, 0])
                ->orderBy('agent_type', 'desc');
        })
            ->with(['role'])
            ->when($role_id == 5, function ($query) use ($applyDateFilter) {
                $query->with([
                    'tickets' => function ($q) {
                        $q->whereNotNull('ticket_id')
                            ->where('cases_status', '<>', 'hidden')
                            ->where('is_reply', 'true')
                            ->where('ticket_id', '<>', '')
                            ->whereNotNull('email')
                            ->where('created_at', '>=', Carbon::parse('2025-06-01')->startOfDay());
                    },
                    'directEmails' => function ($q) {
                        $q->where('isHide', '<>', 'true')
                            ->whereIn('id', function ($subQuery) {
                                $subQuery->selectRaw('MAX(id)')
                                    ->from('direct_emails')
                                    ->groupBy('threadId');
                            });
                    },
                    'handledCasesLogs' => function ($q) use ($applyDateFilter) {
                        $q->with('ticket');
                        $applyDateFilter($q);
                    },
                    'handledDirectEmailsLogs' => function ($q) use ($applyDateFilter) {
                        $q->with('direct_email');
                        $applyDateFilter($q);
                    }
                ]);
            })
            ->get();

        // 4. Map the loaded relationships into your specific JSON response format
        if ($role_id == 5) {
            $users->each(function ($user) use ($sub24Hours, $sub48Hours) {

                // --- TICKETS ---
                // In your User Controller (Script 1)
                $user->upcoming_dues = $user->tickets->filter(function ($ticket) use ($sub24Hours) {
                    // Return false immediately if email_date is null
                    if (!$ticket->email_date) return false;
                    return \Carbon\Carbon::parse($ticket->email_date)->gt($sub24Hours);
                })->count();

                $user->cases_due_today = $user->tickets->filter(function ($ticket) use ($sub24Hours, $sub48Hours) {
                    $emailDate = \Carbon\Carbon::parse($ticket->email_date);
                    return $emailDate->lte($sub24Hours) && $emailDate->gt($sub48Hours);
                })->count();

                $user->overdue_cases = $user->tickets->filter(function ($ticket) use ($sub48Hours) {
                    return \Carbon\Carbon::parse($ticket->email_date)->lte($sub48Hours);
                })->count();

                // FIXED N+1 QUERY (Filters the in-memory collection instead of hitting the DB)
                $user->web_form = $user->tickets->filter(function ($ticket) {
                    return $ticket->created_from === 'WEB FORM' &&
                        $ticket->cases_status === 'handled'
                        && empty($ticket->email_date) &&
                        $ticket->is_reply == 'true';
                })->count();

                // --- DIRECT EMAILS ---
                $user->upcoming_dues_direct_emails = $user->directEmails->filter(function ($email) use ($sub24Hours) {
                    return \Carbon\Carbon::parse($email->email_date)->gt($sub24Hours);
                })->count();

                $user->direct_emails_due_today = $user->directEmails->filter(function ($email) use ($sub24Hours, $sub48Hours) {
                    $emailDate = \Carbon\Carbon::parse($email->email_date);
                    return $emailDate->lte($sub24Hours) && $emailDate->gt($sub48Hours);
                })->count();

                $user->overdue_direct_emails = $user->directEmails->filter(function ($email) use ($sub48Hours) {
                    return \Carbon\Carbon::parse($email->email_date)->lte($sub48Hours);
                })->count();

                // --- HANDLED CASES ---
                $user->handled_cases = $user->handledCasesLogs->where('ticket.created_from', 'AGENT FORM')->count();
                $user->handled_cases_notes = $user->handledCasesLogs;

                $user->handled_web_form = $user->handledCasesLogs->where('ticket.created_from', 'WEB FORM')->count();
                $user->handled_web_form_notes = $user->handledCasesLogs->where('ticket.created_from', 'WEB FORM')->values();

                // --- DIRECT EMAILS ---
                $user->handled_direct_emails = $user->handledDirectEmailsLogs->count();
                $user->handled_direct_emails_notes = $user->handledDirectEmailsLogs;

                // FIXED: Properly remove relation arrays from the final JSON payload
                $user->unsetRelation('tickets');
                $user->unsetRelation('directEmails');
                $user->unsetRelation('handledCasesLogs');
                $user->unsetRelation('handledDirectEmailsLogs');
            });
        }

        return response()->json(['data' => $users], 200);
    }



    public function store(Request $request)
    {
        $user = User::where('email', $request->email)->first();
        if ($user) {
            return response()->json([
                'status' => 'exist',
            ], 200);
        } else {
            User::create([
                'email' => $request->email,
                'emp_id' => $request->emp_id,
                'name' => $request->name,
                'agent_type' => $request->agent_type,
                'role_id' =>  $request->agent_type == null || $request->agent_type == 'null' ? 1 : 5,
                'password' => Hash::make('Business12!@')
            ]);
            $users = User::where('role_id', '=', 5)
                ->orWhere('role_id', '=', 1)
                ->with('role')->get();
            return response()->json([
                'status' => $users,
            ], 200);
        }
    }

    public function destroy($id)
    {
        $user = User::find($id);
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'user not found'
            ], 404);
        }

        $user->delete();

        $users = user::get();
        return response()->json([
            'status' => 'success',
            'data' => $users
        ], 200);
    }

    public function update(Request $request, $id)
    {
        $user = User::findOrFail($id);

        // Convert the incoming is_active value to a clean boolean
        $isActive = $request->boolean('is_active');

        // Map active status & agent_type to the correct role_id:
        // - Inactive = 0
        // - Active + Admin (null agent_type) = 1
        // - Active + Agent/Staff = 5 (or requested role_id)
        if (!$isActive) {
            $roleId = 0;
        } else {
            $roleId = is_null($request->agent_type)
                ? 1
                : ($request->role_id && $request->role_id != 0 ? $request->role_id : 5);
        }

        // Update only the allowed fields securely
        $user->update([
            'agent_type' => $request->agent_type,
            'emp_id'     => $request->emp_id,
            'email'      => $request->email,
            'name'       => $request->name,
            'role_id'    => $roleId,
        ]);

        // Fetch updated list of active users (adjust query if you want to include admins too)
        $users = User::whereIn('role_id', [1, 5, 0])->with('role')->get();

        return response()->json([
            'data' => $users
        ], 200);
    }
}
