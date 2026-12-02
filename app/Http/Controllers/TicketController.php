<?php

namespace App\Http\Controllers;

use App\Mail\AIReferWebForm;
use App\Mail\ShippedProcess;
use App\Models\Activity;
use App\Models\AgentNote;
use App\Models\CustomerDetailsLog;
use App\Models\DecisionMaking;
use App\Models\DirectEmail;
use App\Models\EmailTemplate;
use App\Models\ExportFile;
use App\Models\File;
use App\Models\Receipt;
use App\Models\Replacement;
use App\Models\Ticket;
use App\Models\User;
use Carbon\Carbon;
use GuzzleHttp\Client;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class TicketController extends Controller
{

    public function get_agent_note_by_contact_number(Request $request)
    {
        $number = preg_replace('/\D/', '', $request->phone); // Digits only

        $notes = AgentNote::whereRaw(
            "REGEXP_REPLACE(message, '[^0-9]', '') LIKE ?",
            ['%' . $number . '%']
        )
            ->orderBy('id', 'desc')
            ->with(['user', 'ticket'])
            ->get();

        if ($notes->isNotEmpty()) {
            return response()->json(['result' => $notes], 200);
        }
        // if ($notes->isEmpty()) {
        //     $ticket = Ticket::whereRaw(
        //         "REGEXP_REPLACE(phone, '[^0-9]', '') = ?",
        //         [$number]
        //     )
        //         ->orWhereRaw(
        //             "REGEXP_REPLACE(phone2, '[^0-9]', '') = ?",
        //             [$number]
        //         )
        //         ->with(['user']) // make sure this relation exists
        //         ->first();
        //     if ($ticket) {
        //         return response()->json(['result' => [
        //             'id' =>  random_int(100000, 999999),
        //             'ticket_id' => $ticket->id ?? null,
        //             'user_id' => $ticket->user->id ?? null,
        //             'message' => $number ?? '',
        //             'user' => $ticket->user ?? null,
        //             'ticket' => $ticket,
        //         ]], 200);
        //     }
        // }
        return response()->json(['error' => 'Data not found'], 404);
    }


    public function export_process_ticket(Request $request)
    {
        // Convert DD-MM-YYYY to Carbon dates
        $start = $request->start ? Carbon::createFromFormat('d-m-Y', $request->start)->startOfDay() : null;
        $end = $request->end ? Carbon::createFromFormat('d-m-Y', $request->end)->endOfDay() : null;

        // Base query
        $query = Activity::whereIn('type', ['REFUND SHIPPED', 'REPLACEMENT SHIPPED'])->with(['ticket', 'cases_log', 'decision', 'refund', 'replacement', 'receipt', 'validate', 'replacement_shipped']);

        if ($start && $end) {
            $query->whereHas('ticket', function ($q) {
                $q->where('status', 'PROCESSED TICKET');
            });
            $query->whereBetween('created_at', [$start, $end]);
        }

        // Get all relevant activities
        $activities = $query->get();

        // Group by ticket_id and get the latest activity for each
        $latestActivities = $activities
            ->sortByDesc('created_at')
            ->unique('ticket_id') // or use $activity->ticket->id if ticket_id isn't directly available
            ->values(); // reindex the collection

        return response()->json([
            'result' => $latestActivities,
        ], 200);
    }

    public function accept_acknowledge(Request $request)
    {
        $ticket = Ticket::where('id', $request->id)->first();
        if ($ticket) {
            $ticket->update([
                'asc_status' => 'acknowledged'
            ]);
        }
        return response()->json([
            'result' => 'success',
        ], 200);
    }
    public function received_item(Request $request)
    {
        $ticket = Ticket::where('id', $request->id)->first();
        if ($ticket) {
            $ticket->update([
                'received_at' => $request->received_at
            ]);
        }
        return response()->json([
            'result' => 'success',
        ], 200);
    }
    public function escalated(Request $request)
    {
        Ticket::where('id', $request->id)->update([
            'isEscalated' => 'true'
        ]);
        return response()->json([
            'result' => 'success',
        ], 200);
    }

    public function change_check_all(Request $request)
    {
        foreach ($request->all as $key => $value) {
            $ticket = Ticket::find($value);
            $ticket->update([
                'isExported' => $request->isCheck ? 'true' : null,
            ]);
        }
        return response()->json([
            'result' => 'success',
        ], 200);
    }
    public function change_isExport(Request $request)
    {
        $ticket = Ticket::find($request->id);
        $ticket->update([
            'isExported' => $request->status,
        ]);
        return response()->json([
            'result' => 'success',
        ], 200);
    }
    public function ticket_export_status(Request $request)
    {
        if ($request->type != 'uncheck') {
            foreach ($request->data as $key => $value) {
                Ticket::where('id', $value)->update([
                    'isExported' => 'true'
                ]);
            }
        }
    }
    public function upload_rma_request(Request $request)
    {
        // Find the ticket by ID
        $ticket = Ticket::where('id', $request->ticket_id)->first();

        $ticket->update([
            'status' => 'RMA ISSUED'
        ]);
        $path = null;
        if ($request->hasFile('file')) {
            $path = $request->file('file')->store(date("Y"), 's3');
            $url = Storage::disk('s3')->url($path);
            File::create([
                'ticket_id' => $request->ticket_id,
                'url' => $url,
                'type' => 'rma_upload',
            ]);
        }

        // Create an activity record
        Activity::create([
            'user_id' => $request->user_id,
            'ticket_id' => $request->ticket_id,
            'type' => 'RMA ISSUED',
            'message' => json_encode([
                'path' => $path,
                'request_data' => $request->all()
            ])
        ]);

        return 'success';
    }

    public function get_tickets_warehouse($country)
    {
        // Define the warehouse status based on the country
        $status = ($country == 'CA') ? 'CA WAREHOUSE' : (($country == 'US') ? 'US WAREHOUSE' : null);

        if ($status) {
            $query = Ticket::where([['status', '=', $status], ['country', '=', $country]])
                ->with(['refund', 'repair', 'receipt', 'replacement', 'decision_making', 'user']);
            $data = $query->get();
        } else {
            $data = [];
        }

        return response()->json([
            'data' => $data,
        ], 200);
    }

    public function get_ticket_by_id($id)
    {
        $tickets = Ticket::where('id', $id)->with(['refund', 'repair', 'receipt', 'replacement', 'decision_making', 'user', 'internal'])->first();

        return response()->json([
            'result' => $tickets
        ], 200);
    }

    public function search_lookup_tickets(Request $request)
    {
        $query = Ticket::query()->with(['user']);

        // Apply filters based on request inputs
        if (isset($request->ticket_id)) {
            $query->where('ticket_id', $request->input('ticket_id'));
            $tickets = $query->get();
        }

        if (isset($request->phone)) {
            $query->orWhere('phone', $request->input('phone'));
            $tickets = $query->get();
        }
        if (isset($request->phone2)) {
            $query->orWhere('phone2', $request->input('phone2'));
            $tickets = $query->get();
        }

        if (isset($request->email)) {
            $query->orWhere('email', $request->input('email'));
            $tickets = $query->get();
        }

        if (isset($request->serial_number)) {
            $query->orWhere('serial_number', $request->input('serial_number'));
            $tickets = $query->get();
        }

        if (isset($request->model)) {
            $query->orWhere('model', $request->input('model'));
            $tickets = $query->get();
        }

        if (isset($request->fname)) {
            $query->orWhere('fname', $request->input('fname'));
            $tickets = $query->get();
        }

        if (isset($request->lname)) {
            $query->orWhere('lname', $request->input('lname'));
            $tickets = $query->get();
        }

        return response()->json([
            'result' => $tickets
        ], 200);
    }
    public function check_serial_number($serial_number)
    {
        $ticket = Ticket::where('serial_number', $serial_number)->first();
        return response()->json([
            'result' => $ticket
        ], 200);
    }
    public function resend_email_templete(Request $request)
    {
        if ($request->call_type == 'CF-Warranty Claim' || $request->call_type == 'Safety Issue') {
            $this->send_warranty_email($request->recipient, $request->subject, $request->body);
        } else if ($request->call_type == 'Parts') {
            $this->send_parts_email($request->recipient, $request->subject, $request->body);
        }
        return response()->json([
            'result' => 'success'
        ], 200);
    }

    public function send_warranty_email($recipient, $subject, $body)
    {
        $scriptUrl = env('WARRANTY_SEND_APPSCRIPT');

        $params = [
            'recipient' => $recipient,
            'subject' => $subject,
            'body' => $body
        ];
        $client = new Client();
        $response = $client->post($scriptUrl, [
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded'
            ],
            'form_params' => $params
        ]);
        $body = $response->getBody()->getContents();
        return $body;
    }
    public function send_parts_email($recipient, $subject, $body)
    {
        $scriptUrl = env('PARTS_SEND_APPSCRIPT');
        $params = [
            'recipient' => $recipient,
            'subject' => $subject,
            'body' => $body
        ];
        $client = new Client();
        $response = $client->post($scriptUrl, [
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded'
            ],
            'form_params' => $params
        ]);
        $body = $response->getBody()->getContents();
        return $body;
    }
    public function move_ticket_assignment(Request $request)
    {
        $ticket = Ticket::where('id', $request->ticket_id)->first();
        // if ($ticket->call_type == 'TS-Tech Support' && $request->call_type == 'CF-Warranty Claim') {
        //     $this->send_warranty_email($request->recipient, $request->subject, $request->body);
        // } else if ($ticket->call_type == 'TS-Tech Support' && $request->call_type == 'Parts') {
        //     $this->send_parts_email($request->recipient, $request->subject, $request->body);
        // }
        $move = $ticket->move_status ? $ticket->call_type . ' move to ' . $request->call_type : $ticket->call_type . ' move to ' . $request->call_type;
        $status = match ($request->call_type) {
            'CF-Warranty Claim' => 'WARRANTY VALIDATION',
            'Parts'             => 'PARTS VALIDATION',
            'Safety Issue'      => 'SAFETY ISSUE VALIDATION',
            default             => 'TECH VALIDATION',
        };
        $ticket->update([
            'user_id'     => $this->queueing($request->call_type),
            'call_type'   => $request->call_type,
            'move_status' => $move,
            'status'      => $status,
        ]);
        Activity::create([
            'user_id' => $request->user['id'],
            'ticket_id' => $request->ticket_id,
            'type' => 'TRANSFER TICKET',
            'message' => $move
        ]);
        return response()->json([
            'result' => 'success'
        ], 200);
    }
    public function create_verify_tickets(Request $request)
    {
        ExportFile::create([
            'export_name' => $request->search
        ]);
    }
    public function export_ticket_files(Request $request)
    {
        ini_set('memory_limit', '512M');
        set_time_limit(300); // 5 minutes max
        $searchQuery = $request->input('search');
        $status      = $request->input('status');
        $callType    = $request->input('call_type');
        $model       = $request->input('model');
        $dateStatus  = $request->input('date_status');
        $startDate   = $request->input('start');
        $endDate     = $request->input('end');
        $checked     = $request->input('checked');
        $ticketId    = $request->input('ticket_id');
        $fullname    = $request->input('fullname');
        $is_downloaded    = $request->input('is_downloaded');
        $process_type    = $request->input('process_type');

        // Helper function to check for valid frontend inputs (ignoring string 'null'/'undefined')
        $isValid = fn($val) => !empty($val) && !in_array($val, ['null', 'undefined'], true);

        // 2. Base query with eager loading
        $query = Ticket::query()->with([
            'refund',
            'repair',
            'receipt',
            'replacement',
            'decision_making',
            'user',
            'validate',
            'agent_notes',
            'cases_logs',
            'repair_information',
            'activities',
            'activity',
            'emails'
        ]);

        // 3. Apply Filters using fluent when() clauses
        $query->when($request->user_id, function ($q, $userId) {
            $q->where('user_id', $userId);
        });


        $query->when($searchQuery, function ($q, $search) {
            $q->where(function ($sub) use ($search) {
                $sub->where('id', $search)
                    ->orWhere('ticket_id', $search)
                    ->orWhere('fname', $search)
                    ->orWhere('lname', $search)
                    ->orWhereRaw('REGEXP_REPLACE(phone, "[^0-9]", "") = ?', [$search]);
            });
        });

        // Consolidated & Fixed Status Logic
        $query->when($isValid($status), function ($q) use ($status, $startDate, $endDate, $isValid, $process_type) {
            match ($status) {
                'WARRANTY CLOSED' => $q->where('status', 'CLOSED')->where('call_type', 'CF-Warranty Claim'),
                'PARTS CLOSED'    => $q->where('status', 'CLOSED')->where('call_type', 'Parts'),
                'TECH CLOSED'     => $q->where('status', 'CLOSED')->where('call_type', 'TS-Tech Support'),
                'WEB FORM', 'AGENT FORM' => $q->where('created_from', $status),
                'PROCESSED TICKET' => $q->where('call_type', 'CF-Warranty Claim')
                    ->where('status', $status)
                    ->when($isValid($startDate) && $isValid($endDate) && $isValid($process_type), function ($sub) use ($startDate, $endDate, $process_type) {
                        // Enclose the OR logic inside a nested where group
                        $sub->where(function ($group) use ($startDate, $endDate, $process_type) {
                            $group->whereHas($process_type, function ($rel) use ($startDate, $endDate) {
                                $rel->whereBetween('created_at', [$startDate, $endDate]);
                            });
                        });
                    }),
                'PARTS PROCESSED TICKET' => $q->where('call_type', 'Parts')->where('status', $status),
                'SAFETY ISSUE PROCESSED TICKET' => $q->where('call_type', 'Safety Issue')->where('status', $status),
                default  => $q->where('status', $status),
            };
        });

        $query->when($isValid($callType), function ($q) use ($callType) {
            $q->where('call_type', $callType);
        });

        // $query->when($isValid($model), function ($q) use ($model) {
        //     $q->whereIn('item_number', explode(',', $model));
        // });
        $query->when($isValid($model), function ($q) use ($model) {
            $modelArray = array_map('trim', explode(',', $model));
            $q->where(function ($subQuery) use ($modelArray) {
                foreach ($modelArray as $singleModel) {
                    $subQuery->orWhere('item_number', 'like', "%{$singleModel}%");
                }
            });
        });

        if ($startDate && $endDate && $dateStatus) {
            match ($dateStatus) {
                'Validation Date' => $query->whereHas('activity', function ($q) use ($startDate, $endDate) {
                    $q->whereBetween('created_at', [$startDate, $endDate]);
                }),
                'Last Updated'    => $query->whereBetween('latest_updated', [$startDate, $endDate]),
                default           => $query->whereBetween('created_at', [$startDate, $endDate]),
            };
        }


        $query->when($isValid($is_downloaded), function ($q) use ($is_downloaded) {
            if ($is_downloaded === 'false' || $is_downloaded === '0') {
                // Not downloaded / Not exported
                $q->whereNull('isExported');
            } elseif ($is_downloaded === 'true' || $is_downloaded === '1') {
                // Already downloaded / Exported
                $q->whereNotNull('isExported');
            }
        });
        // 4. Sorting
        // if (in_array($checked, ['asc', 'desc'])) {
        //     $query->orderByRaw("isExported IS NULL " . strtoupper($checked));
        // } elseif (in_array($ticketId, ['asc', 'desc'])) {
        //     $query->orderBy('id', $ticketId);
        // } elseif (in_array($fullname, ['asc', 'desc'])) {
        //     $query->orderBy('fname', $fullname);
        // } else {
        //     $query->orderBy('updated_at', 'desc');
        // }

        $query->orderBy('created_at', 'asc');
        $allTickets = $query->lazy(1000)->map(function ($ticket) {
            return $ticket->toArray();
        });
        return response()->json([
            'data' => $allTickets
        ], 200);
    }

    public function verify_tickets(Request $request)
    {
        $export = ExportFile::where('export_name', $request->searchData)->first();

        $is_downloaded    = $request->input('is_downloaded');
        $searchQuery = $request->search;
        $isValid = fn($val) => !empty($val) && !in_array($val, ['null', 'undefined'], true);

        // Get all column names of the table
        $columns = Schema::getColumnListing('tickets');

        // Start the query builder
        $query = Ticket::query()->with(['refund', 'repair', 'receipt', 'replacement', 'decision_making', 'user', 'activity', 'validate', 'agent_notes', 'cases_logs']);
        if ($request->status == 'WARRANTY CLOSED') {
            $query->where('status', '=', 'CLOSED');
            $query->where('call_type', '=', 'CF-Warranty Claim');
        } else if ($request->status == 'PARTS CLOSED') {
            $query->where('status', '=', 'CLOSED');
            $query->where('call_type', '=', 'PARTS');
        } else if ($request->status && !in_array($request->status, ['null', 'undefined'], true)) {
            if (in_array($request->status, ['WEB FORM', 'AGENT FORM'])) {
                $query->orWhere('created_from', '=', $request->status);
            } else if (!in_array($request->status, ['SAFETY ISSUE PROCESSED TICKET', 'PARTS PROCESSED TICKET', 'PROCESSED TICKET'])) {
                $query->where('status', '=', $request->status);
            } else {
                $query->where('status', '=', $request->status);
            }
        }

        // Filter by export status
        if ($request->export === 'checked') {
            $query->where('isExported', '=', 'true');
        } else if ($request->export === 'uncheck') {
            $query->whereNull('isExported');
        }

        // $query->when($isValid($is_downloaded), function ($q) use ($is_downloaded) {
        //     if ($is_downloaded === 'false' || $is_downloaded === '0') {
        //         // Not downloaded / Not exported
        //         $q->whereNull('isExported');
        //     } elseif ($is_downloaded === 'true' || $is_downloaded === '1') {
        //         // Already downloaded / Exported
        //         $q->whereNotNull('isExported');
        //     }
        // });

        // Sorting by export status
        if (in_array($request->checked, ['asc', 'desc'])) {
            $query->orderByRaw($request->checked === 'asc' ? 'isExported IS NULL ASC, isExported ASC' : 'isExported IS NULL DESC, isExported DESC');
        }

        // Sorting by ticket ID
        if (in_array($request->ticket_id, ['asc', 'desc'])) {
            $query->orderBy('id', $request->ticket_id);
        }

        // Sorting by full name
        if (in_array($request->fullname, ['asc', 'desc'])) {
            $query->orderBy('fname', $request->fullname);
        }

        // Filter by model
        if ($request->model && !in_array($request->model, ['null', 'undefined'], true)) {
            $models = explode(',', $request->model);
            $query->whereIn('item_number', $models);
        }

        // Filter by call type
        if ($request->call_type && !in_array($request->call_type, ['null', 'undefined'], true)) {
            $query->where('call_type', '=', $request->call_type);
        }

        // Filter by date range
        if ($request->start && $request->end && !in_array($request->start, ['null', 'undefined'], true) && !in_array($request->end, ['null', 'undefined'], true)) {
            $startTime = Carbon::createFromFormat('Y-m-d', $request->start)->startOfDay();
            $endTime = Carbon::createFromFormat('Y-m-d', $request->end)->endOfDay();

            if ($request->date_status === 'Date Created') {
                $query->whereBetween('created_at', [$startTime, $endTime]);
            } elseif ($request->date_status === 'Validation Date') {
                $query->whereHas('validate', function ($q) use ($startTime, $endTime) {
                    $q->whereBetween('created_at', [$startTime, $endTime]);
                });
            } elseif ($request->date_status === 'Last Updated') {
                $query->whereHas('agent_notes', function ($q) use ($startTime, $endTime) {
                    $q->whereBetween('created_at', [$startTime, $endTime]);
                })->orWhereHas('cases_logs', function ($q) use ($startTime, $endTime) {
                    $q->whereBetween('created_at', [$startTime, $endTime]);
                });
            } else {
                $query->whereBetween('created_at', [$startTime, $endTime]);
            }
        }

        $data = $query->get();


        // foreach ($data as $result) {
        //     if (isset($result->activity->user_id)) {
        //         $activity = Activity::where('user_id', '=', $result->activity->user_id)
        //             ->where('type', '=', 'WARRANTY VALIDATION')
        //             ->first();

        //         if (isset($activity->user_id)) {
        //             $object = json_decode($activity->message);
        //             $user = User::where('id', $result->activity->user_id)->first();
        //             if ($user['agent_type'] == 'Warranty') {
        //                 $result['validator'] = $user;
        //             } else {
        //                 $user2 = User::where('emp_id', $object->emp_id)->first();
        //                 $result['validator'] = $user2;
        //             }
        //         }
        //     }
        // }

        // if ($request->export == 'checked' || $request->export == 'uncheck') {
        //     if ($request->status == 'REPLACEMENT' || $request->status == 'REFUND' || $searchQuery == 'REPLACEMENT' || $searchQuery == 'REFUND') {
        //         foreach ($data as $key => $value) {
        //             $emailData = [
        //                 'ticket_id' => $value->ticket_id,
        //                 'fname' => $value->fname,
        //                 'lname' => $value->lname,
        //                 'email' => $value->email, // Customer's email
        //                 'issue' => $value->issue,
        //                 'explanation' => $value->explanation,
        //                 'user_name' => $value->user->name, // Ticket handler's name
        //             ];
        //             // Mail::to($value['email'])->send(new ShippedProcess($emailData));
        //         }
        //     }
        // }


        if ($export) {
            return response()->json([
                'data' => $data ?? [],
                'result' => 'exist'
            ], 200);
        } else {
            return response()->json([
                'data' => $data ?? [],
                'result' => 'unexist'
            ], 200);
        }
    }
    public function transfer_ticket_cases(Request $request)
    {
        $ticket = Ticket::where('ticket_id', $request->ticket_id);
        $ticket->update([
            'user_id' => $request->user_id
        ]);

        CustomerDetailsLog::create([
            'ticket_id' => $request->ticket_id,
            'transfer_from' => $request->transfer_from,
            'transfer_to' => $request->transfer_to,
        ]);
    }
    public function forward_ticket(Request $request)
    {

        $subject = '';
        $length = strlen($request->id);
        $id = '';
        if ($length == 1) {
            $id = date("dmy") . '00000' . $request->id;
        } else if ($length == 2) {
            $id = date("dmy") . '0000' . $request->id;
        } else {
            $id = date("dmy") . '000' . $request->id;
        }

        if ($request->call_type == 'Parts') {
            $subject = 'PS' . $id;
        } else if ($request->call_type == 'CF-Warranty Claim') {
            $subject = 'CF' . $id;
        } else {
            $subject = 'TS' . $id;
        }

        $ticket = Ticket::where('id', $request->id)->with('user')->first();

        $ticket->update([
            'call_type' => $request->where_to_move == 'WARRANTY VALIDATION' ? 'CF-Warranty Claim' : 'Parts',
            'status' => $request->where_to_move
        ]);
        Activity::create([
            'user_id' => $request->user_id,
            'ticket_id' => $request->id,
            'type' => 'CHANGE CALL TYPE',
            'message' => json_encode($request->all())
        ]);

        $newData = array_merge($ticket->user->toArray(), [
            'id' => $request->id,
            'ticket_id' => $subject,
            'call_type' => $request->where_to_move == 'WARRANTY VALIDATION' ? 'CF-Warranty Claim' : 'Parts',
            'email' => $ticket->email,
            'isSendEmail' => 'true',
        ]);

        $emailController = App::make(EmailTemplateController::class);
        $emailController->send_mail_create_ticket_form($newData);

        return response()->json([
            'result' => $ticket
        ], 200);
    }
    public function search_tickets(Request $request)
    {
        // Initialize the query builder
        $query = Ticket::query();

        // Add the date range filter if start and end are provided
        if ($request->has('start') && $request->has('end')) {
            $startTime = Carbon::createFromFormat('Y-m-d', $request->start)->startOfDay();
            $endTime = Carbon::createFromFormat('Y-m-d', $request->end)->endOfDay();
            $query->whereBetween('created_at', [$startTime, $endTime]);
        }

        // Add item_number condition if provided
        if ($request->model) {
            $query->where('item_number', '=', $request->model);
        }
        if ($request->call_type) {
            $query->where('call_type', '=', $request->call_type);
        }


        $tickets = $query->paginate(10);
        // Return the result as JSON
        return response()->json([
            'data' => $tickets
        ], 200);
    }
    public function get_tickets_by_email($email)
    {
        $tickets = Ticket::where('email', '=', $email)->get();
        return response()->json([
            'result' => $tickets
        ], 200);
    }

    public function transfer_ticket(Request $request, $id)
    {
        foreach ($request->selected as $key => $value) {
            $ticket = Ticket::where('id', '=', $value['id'])->first();
            $ticket->update([
                'user_id' => $request->agent
            ]);
        }
        return response()->json([
            'result' => 'success'
        ], 200);
    }
    public function close_ticket(Request $request, $id)
    {
        $ticket = Ticket::where('id', '=', $id)->first();
        $ticket->update([
            'reason_to_close' => $request->reason,
            'status' => 'CLOSED'
        ]);

        // Activity::create([
        //     'user_id' => $request->user['id'],
        //     'ticket_id' => $id,
        //     'type' => $request->type,
        //     'message' => json_encode($request->all())
        // ]);
        Activity::create([
            'user_id' => $request->user['id'],
            'ticket_id' => $id,
            'type' => 'TICKET CLOSED',
            'message' => $request->reason
        ]);
    }
    public function get_tickets_by_asc(Request $request, $status)
    {
        // Get the email of the user with the given ID
        $check = User::where('id', $request->id)->first();
        if (!$check) {
            return response()->json(['error' => 'User not found'], 404);
        }

        // Find all users with the same email
        $users = User::where('email', $check->email)->pluck('id');

        // Build the ticket query
        $query = Ticket::whereIn('asc_id', $users);

        if ($status == 'REPAIRED' || $status == 'NOT REPAIRED' || $status == 'REPAIR' || $status == 'REPAIR UNSUCCESSFUL') {
            if ($status == 'NOT REPAIRED') {
                $query->whereIn('decision_status', ['NOT REPAIRED', 'REPAIR UNSUCCESSFUL']);
            } else {
                $query->where('decision_status', $status);
            }
        } else {
            $query->whereIn('decision_status', ['REPAIR', 'REPAIRED', 'NOT REPAIRED', 'REPAIR UNSUCCESSFUL']);
        }
        $result = $query->with(['asc'])->get();

        return response()->json([
            'result' => $result
        ], 200);
    }

    public function update(Request $request, $id)
    {

        $ticket = Ticket::where('id', $id)->first();
        if ($ticket) {
            $ticket->update($request->all());
        }
        $receipt = Receipt::where('ticket_id', $id)->first();
        if ($receipt) {
            $receipt->update([
                'store' => $request->store
            ]);
        } else {
            Receipt::create([
                'store' => $request->store,
                'user_id' => $ticket->user_id,
                'ticket_id' => $id,
                'retailers_price' => 0,
                'discount' => 0,
                'total_price' => 0,
                'refurbished' => 'true',
                'notes' => '',
            ]);
        }
        return response()->json([
            'result' => $ticket
        ], 200);
    }
    public function get_tickets_by_warehouse(Request $request, $country)
    {
        // $ticket = Ticket::where([
        //     ['country','=',$country],
        //     ['status','=','WAREHOUSE']
        // ])->get();
        if ($request->search) {
            $ticket = Ticket::where([
                ['country', '=', $country],
                ['ticket_id', '=', $request->search],
                ['status', '=', $country == 'CA' ? 'CA WAREHOUSE' : 'US WAREHOUSE']
            ])->get();
        } else {
            $ticket = Ticket::where([
                ['country', '=', $country],
                ['status', '=', $country == 'CA' ? 'CA WAREHOUSE' : 'US WAREHOUSE']
            ])->get();
        }


        return response()->json([
            'result' => $ticket
        ], 200);
    }
    public function get_tickets_by_ticket_id($ticket_id)
    {
        $ticket = Ticket::where('id', $ticket_id)->with(['repair_files', 'decision_making', 'replacement', 'receipt', 'refund', 'repair', 'callbacks'])->first();
        $asc = DecisionMaking::where('id', $ticket->decision_making_id)->with(['user'])->first();
        return response()->json([
            'result' => array_merge($ticket->toArray(), ['asc' => $asc ? $asc->toArray() : null]),
        ], 200);
    }

    public function get_tickets_by_ticket_details_id($ticket_id)
    {
        $ticket = Ticket::where('ticket_id', $ticket_id)->with(['decision_making', 'replacement', 'receipt', 'refund', 'repair', 'dealer'])->first();
        $asc = DecisionMaking::where('id', $ticket->decision_making_id)->with(['user'])->first();
        return response()->json([
            'result' => array_merge($ticket->toArray(), ['asc' => $asc ? $asc->toArray() : null]),
        ], 200);
    }

    public function update_tickets_status(Request $request, $id)
    {
        $ticket = Ticket::where('id', $id)->first();
        $ticket->update([
            'status' => $request->status,
            'reason_to_close' => ($request->data['reason'] ?? '') . ' : ' . ($request->data['notes'] ?? ''),
        ]);
        $user = User::find($request->user_id);

        $ticketArray = $ticket instanceof Ticket ? $ticket->toArray() : [];

        if ($request->from == 'warehouse') {
            Activity::create([
                'user_id' => $request->user_id,
                'ticket_id' => $id,
                'type' => 'WAREHOUSE RECEIVED',
                'message' => json_encode(array_merge($ticketArray, ['replacement' => $request->data]))
            ]);
        }
        Activity::create([
            'user_id' => $request->user_id,
            'ticket_id' => $id,
            'type' => 'ASSIGNED TO',
            'message' => json_encode(array_merge($ticketArray, ['data' => $request->all()]))
        ]);
        $ticket->update([
            'validation_date' => Carbon::today()
        ]);
        return response()->json([
            'result' => $ticket
        ], 200);
    }
    public function update_explanation(Request $request, $id)
    {
        $ticket = Ticket::where('id', $id)->first();
        $ticket->update([
            'explanation' => $request->explanation
        ]);
        return response()->json([
            'result' => $ticket
        ], 200);
    }


    public function index(Request $request)
    {
        // 1. Get input values
        $searchQuery = $request->input('search');
        $status      = $request->input('status');
        $callType    = $request->input('call_type');
        $model       = $request->input('model');
        $dateStatus  = $request->input('date_status');
        $startDate   = $request->input('start');
        $endDate     = $request->input('end');
        $checked     = $request->input('checked');
        $ticketId    = $request->input('ticket_id');
        $fullname    = $request->input('fullname');
        $is_downloaded    = $request->input('is_downloaded');
        $process_type    = $request->input('process_type');

        // Helper function to check for valid frontend inputs (ignoring string 'null'/'undefined')
        $isValid = fn($val) => !empty($val) && !in_array($val, ['null', 'undefined'], true);

        // 2. Base query with eager loading
        $query = Ticket::query()->with([
            'refund',
            'repair',
            'receipt',
            'replacement',
            'decision_making',
            'user',
            'validate',
            'repair_information',
            'replacement_shipped',
            'refund_shipped',
            'activity'
        ]);

        // 3. Apply Filters using fluent when() clauses
        $query->when($request->user_id, function ($q, $userId) {
            $q->where('user_id', $userId);
        });


        $query->when($searchQuery, function ($q, $search) {
            $q->where(function ($sub) use ($search) {
                $sub->where('id', $search)
                    ->orWhere('ticket_id', $search)
                    ->orWhere('fname', 'like', "%{$search}%")
                    ->orWhere('lname', 'like', "%{$search}%")
                    // Combines fname and lname to search the full name
                    ->orWhereRaw("CONCAT(fname, ' ', lname) LIKE ?", ["%{$search}%"])
                    ->orWhereRaw('REGEXP_REPLACE(phone, "[^0-9]", "") = ?', [$search]);
            });
        });
        // Consolidated & Fixed Status Logic
        $query->when($isValid($status), function ($q) use ($status, $startDate, $endDate, $isValid, $process_type) {
            match ($status) {
                'WARRANTY CLOSED' => $q->where('status', 'CLOSED')->where('call_type', 'CF-Warranty Claim'),
                'PARTS CLOSED'    => $q->where('status', 'CLOSED')->where('call_type', 'Parts'),
                'TECH CLOSED'     => $q->where('status', 'CLOSED')->where('call_type', 'TS-Tech Support'),
                'WEB FORM', 'AGENT FORM' => $q->where('created_from', $status),
                'PROCESSED TICKET' => $q->where('call_type', 'CF-Warranty Claim')
                    ->where('status', $status)
                    ->when($isValid($startDate) && $isValid($endDate) && $isValid($process_type), function ($sub) use ($startDate, $endDate, $process_type) {
                        // Enclose the OR logic inside a nested where group
                        $sub->where(function ($group) use ($startDate, $endDate, $process_type) {
                            $group->whereHas($process_type, function ($rel) use ($startDate, $endDate) {
                                $rel->whereBetween('created_at', [$startDate, $endDate]);
                            });
                        });
                    }),
                'PARTS PROCESSED TICKET' => $q->where('call_type', 'Parts')->where('status', $status),
                'SAFETY ISSUE PROCESSED TICKET' => $q->where('call_type', 'Safety Issue')->where('status', $status),
                default  => $q->where('status', $status),
            };
        });

        $query->when($isValid($callType), function ($q) use ($callType) {
            $q->where('call_type', $callType);
        });

        $query->when($isValid($model), function ($q) use ($model) {
            $modelArray = array_map('trim', explode(',', $model));
            $q->where(function ($subQuery) use ($modelArray) {
                foreach ($modelArray as $singleModel) {
                    $subQuery->orWhere('item_number', 'like', "%{$singleModel}%");
                }
            });
        });

        if ($startDate && $endDate && $dateStatus) {
            match ($dateStatus) {
                'Validation Date' => $query->whereHas('activity', function ($q) use ($startDate, $endDate) {
                    $q->whereBetween('created_at', [$startDate, $endDate]);
                }),
                'Last Updated'    => $query->whereBetween('latest_updated', [$startDate, $endDate]),
                default           => $query->whereBetween('created_at', [$startDate, $endDate]),
            };
        }

        $query->when($isValid($is_downloaded), function ($q) use ($is_downloaded) {
            if ($is_downloaded === 'false' || $is_downloaded === '0') {
                // Not downloaded / Not exported
                $q->whereNull('isExported');
            } elseif ($is_downloaded === 'true' || $is_downloaded === '1') {
                // Already downloaded / Exported
                $q->whereNotNull('isExported');
            }
        });

        // 4. Sorting
        // if (in_array($checked, ['asc', 'desc'])) {
        //     $query->orderByRaw("isExported IS NULL " . strtoupper($checked));
        // } elseif (in_array($ticketId, ['asc', 'desc'])) {
        //     $query->orderBy('id', $ticketId);
        // } elseif (in_array($fullname, ['asc', 'desc'])) {
        //     $query->orderBy('fname', $fullname);
        // } else {
        //     $query->orderBy('updated_at', 'desc');
        // }


        return response()->json([
            'data' => $query->paginate(10),
        ], 200);
    }
    public function save_direct_emails_parts()
    {
        $scriptUrlParts = 'https://script.google.com/macros/s/AKfycbxB47GclMU6dAK5A7to2-JIOAq1BWKKbPwVmv5-1_jCsSkkA56PjsAY2OZKqrIJ_niW/exec?page=' . '1';
        // This for parts
        $responseParts = Http::get($scriptUrlParts);
        $responseDataParts = $responseParts->json();

        foreach ($responseDataParts as $key => $value) {
            $direct =  DirectEmail::where('threadId', '=', $value['threadId'])->first();
            if (!$direct) {
                $users = User::where('role_id', 5)
                    ->where('agent_type', '=', "Parts")
                    ->get();
                $userWithSmallestCount = null;
                $smallestCount = PHP_INT_MAX; // Initialize with the maximum integer value

                foreach ($users as $user) {
                    $count = DirectEmail::where('user_id', $user->id)->count();

                    if ($count < $smallestCount) {
                        $smallestCount = $count;
                        $userWithSmallestCount = $user;
                    }
                }

                DirectEmail::create([
                    'email' => $value['emails'][0]['from'],
                    'threadId' => $value['threadId'],
                    'user_id' => $userWithSmallestCount->id,
                    'count' => $value['count'],
                    'email_date' => $value['emails'][0]['date'],
                ]);
            } else {
                if ($value['count'] != $direct->count) {
                    $direct->update([
                        'isHide' => 'false'
                    ]);
                }
            }
        }
        return response()->json([
            'result' => $responseDataParts
        ], 200);
    }
    public function save_direct_emails()
    {
        $scriptUrl = 'https://script.google.com/macros/s/AKfycbwpQMUrI6JbMffJkzfIHYD6wZdnpONtQS_ou43KD3BcbkUnVLZLIbs9QusfbHmGeaus/exec?page=' . '1';
        // this for warranty
        $response = Http::get($scriptUrl);
        $responseData = $response->json();
        foreach ($responseData as $key => $value) {
            $direct =  DirectEmail::where('threadId', '=', $value['threadId'])->first();
            if (!$direct) {
                $users = User::where('role_id', 5)
                    ->where('agent_type', '=', "Warranty")
                    ->get();
                $userWithSmallestCount = null;
                $smallestCount = PHP_INT_MAX; // Initialize with the maximum integer value

                foreach ($users as $user) {
                    $count = DirectEmail::where('user_id', $user->id)->count();

                    if ($count < $smallestCount) {
                        $smallestCount = $count;
                        $userWithSmallestCount = $user;
                    }
                }

                DirectEmail::create([
                    'email' => $value['emails'][0]['from'],
                    'threadId' => $value['threadId'],
                    'user_id' => $userWithSmallestCount->id,
                    'count' => $value['count'],
                    'email_date' => $value['emails'][0]['date'],
                ]);
            } else {
                if ($value['count'] != $direct->count) {
                    $direct->update([
                        'isHide' => 'false'
                    ]);
                }
            }
        }
        return response()->json([
            'result' => $responseData
        ], 200);
    }

    public function direct_emails(Request $request)
    {
        // 1. Calculate exact rolling hour boundaries once
        $now = \Carbon\Carbon::now();
        $sub24Hours = $now->copy()->subHours(12);
        $sub48Hours = $now->copy()->subHours(24);

        // 2. Extract the repetitive subquery to keep code clean
        $latestThreadSubquery = function ($query) {
            $query->selectRaw('MAX(id)')
                ->from('direct_emails')
                ->groupBy('threadId');
        };

        if ($request->search == 'over_due') {
            // OVERDUE: Older than 48 hours
            $overdue_cases = DirectEmail::where('user_id', $request->user_id)
                ->where('isHide', 'false')
                ->where('email_date', '<=', $sub48Hours) // Replaces in-memory filter
                ->whereIn('id', $latestThreadSubquery)
                ->with('user')
                ->get();

            return response()->json([
                'data_count' => count($overdue_cases),
                'ticket_count' => 100,
                'result' =>  $overdue_cases,
            ], 200);
        } else if ($request->search == 'upcoming_dues_direct_emails') {
            // UPCOMING DUES (Safe): Less than 24 hours old
            $upcoming_dues = DirectEmail::where('user_id', $request->user_id)
                ->where('isHide', 'false')
                ->where('email_date', '>', $sub24Hours) // Replaces whereDate('>')
                ->whereIn('id', $latestThreadSubquery)
                ->with('user')
                ->get();

            return response()->json([
                'data_count' => count($upcoming_dues),
                'ticket_count' => 100,
                'result' =>  $upcoming_dues,
            ], 200);
        } else if ($request->search == 'handled_direct_emails') {
            // HANDLED: Kept consistent with the < 24 hour logic based on your previous code
            $handled_direct_emails = DirectEmail::where('user_id', $request->user_id)
                ->where('isHide', 'false')
                ->where('email_date', '>', $sub24Hours) // Replaces whereDate('>')
                ->whereIn('id', $latestThreadSubquery)
                ->with('user')
                ->get();

            return response()->json([
                'data_count' => count($handled_direct_emails),
                'ticket_count' => 100,
                'result' =>  $handled_direct_emails,
            ], 200);
        } else if ($request->search == 'due_today') {
            // DUE TODAY (Action Req): Between 24 and 48 hours old
            $cases_due_today = DirectEmail::where('user_id', $request->user_id)
                ->where('isHide', 'false')
                ->where('email_date', '<=', $sub24Hours) // Older than 24h
                ->where('email_date', '>', $sub48Hours)  // But newer than 48h
                ->whereIn('id', $latestThreadSubquery)
                ->with('user')
                ->get();

            return response()->json([
                'data_count' => count($cases_due_today),
                'ticket_count' => 100,
                'result' =>  $cases_due_today,
            ], 200);
        } else {
            // Default search and pagination
            if ($request->user_id != 0) {
                $direct = DirectEmail::where([['user_id', '=', $request->user_id], ['isHide', '=', 'false']])
                    ->whereIn('id', $latestThreadSubquery)
                    ->with('user')
                    ->paginate(10);

                return response()->json([
                    'result' => $direct,
                ], 200);
            } else {
                $direct = DirectEmail::where('email', 'LIKE', "%{$request->where}%")
                    ->whereIn('id', $latestThreadSubquery)
                    ->with('user')
                    ->get();

                return response()->json([
                    'result' => $direct,
                ], 200);
            }
        }
    }
    public function sample()
    {
        $scriptUrl = 'https://script.google.com/macros/s/AKfycbwoOxgrnC0siE7sFm2-c9h16Vko8HchnQm6TEen2vo0zEEjRejUC8l-v9zUVeKydRtg/exec';

        $response = Http::get($scriptUrl);
        $responseData = $response->json();
        foreach ($responseData as $value) {
            $ticket = Ticket::where('ticket_id', $value['ticket_id'])->first();
            if ($ticket) {
                if ($value['email'] == 'support2@curtiscs.com') {
                    $ticket->update([
                        'cases_status' => 'hidden',
                        'email_date' => Carbon::parse($value['date'])->format('Y-m-d H:i:s'),
                        'is_reply' => null
                    ]);
                } else {
                    $ticket->update([
                        'cases_status' => 'handled',
                        'email_date' => Carbon::parse($value['date'])->format('Y-m-d H:i:s'),
                        'is_reply' => 'true'
                    ]);
                }
            }
        }
        return response()->json([
            'result' => $responseData,
        ], 200);
    }

    public function get_email_replies()
    // {
    //     $scriptUrl = 'https://script.google.com/macros/s/AKfycbyKdXAqyj9XWSksiamUAH-yyzT1HCCMiS4O9nldax9Jwwb-xW2lLaS7ifPsbobQ2MPL/exec';

    //     $response = Http::get($scriptUrl);
    //     $responseData = $response->json();
    //     foreach ($responseData as $value) {
    //         $ticket = Ticket::where('ticket_id', $value['ticket_id'])->first();
    //         if ($ticket) {
    //             $ticket->update([
    //                 'cases_status' => 'handled',
    //                 'email_date' => Carbon::parse($value['date'])->format('Y-m-d H:i:s'),
    //                 'is_reply' => 'true'
    //             ]);
    //         }
    //     }
    //     return response()->json([
    //         'result' => $responseData,
    //     ], 200);
    // }
    {
        //old - this is from app script in customer responded
        // $scriptUrl = 'https://script.google.com/macros/s/AKfycbxob6vQdgkIdYj8jPlG2yAOCytLxTeS6AhQLO0lEJbrabk-GpTODq3-yhgNJexjfLIR/exec';
        //new - this is from app script in trial
        $scriptUrl = 'https://script.google.com/macros/s/AKfycbyUurF8B2D8PMMrCFGshRq5ICuwQUl2fmxzwW6jwc7gAtgT_Nr6iVY94-p-6uTV23Zq/exec';

        $response = Http::get($scriptUrl);
        $responseData = $response->json();
        foreach ($responseData as $value) {
            $ticket = Ticket::where('ticket_id', $value['ticket_id'])->first();
            if ($ticket) {
                if ($value['email'] == 'support2@curtiscs.com') {
                    $ticket->update([
                        'cases_status' => 'hidden',
                        'email_date' => Carbon::parse($value['date'])->format('Y-m-d H:i:s'),
                        'is_reply' => null
                    ]);
                } else {
                    $ticket->update([
                        'cases_status' => 'handled',
                        'email_date' => Carbon::parse($value['date'])->format('Y-m-d H:i:s'),
                        'is_reply' => 'true'
                    ]);
                }
            } else {
                $users = User::where('role_id', 5)
                    ->where('agent_type', '=', "Warranty")
                    ->get();
                $userWithSmallestCount = null;
                $smallestCount = PHP_INT_MAX; // Initialize with the maximum integer value

                foreach ($users as $user) {
                    $count = DirectEmail::where('user_id', $user->id)->count();

                    if ($count < $smallestCount) {
                        $smallestCount = $count;
                        $userWithSmallestCount = $user;
                    }
                }
                $de = DirectEmail::where('threadId', '=', $value['threadId'])->first();
                if ($de) {
                    $de->update([
                        'isHide' => $value['isReply'] == "true" ? "false" : "true"
                    ]);
                } else {
                    DirectEmail::create([
                        'email' => $value['email'],
                        'threadId' => $value['threadId'],
                        'user_id' => $userWithSmallestCount->id,
                        'count' => $value['count'] ?? 0,
                        'email_date' => Carbon::parse($value['date'])->format('Y-m-d H:i:s'),
                    ]);
                }
            }
        }
        return response()->json([
            'result' => $responseData,
        ], 200);
    }

    public function get_email_replies_parts()

    {
        //old - this is from app script in customer responded
        // $scriptUrl = 'https://script.google.com/macros/s/AKfycbyJfgd2C_FjuibQGtV82kZBcn5Eh952SEReHBlN8RBMrEZGMcBBdv1GCP71GzpQiGc/exec';
        //new - this is from app script in trial
        $scriptUrl = 'https://script.google.com/macros/s/AKfycbz87cvRQEunpbXVC9Ii7nfmCRnaTsowKRt8mjneaaBTxVFpEOrX0tqnoeb_YKaKAbHk/exec';
        $response = Http::get($scriptUrl);
        $responseData = $response->json();
        foreach ($responseData as $value) {
            $ticket = Ticket::where('ticket_id', $value['ticket_id'])->first();
            if ($ticket) {
                if ($value['email'] == 'parts@curtiscs.com') {
                    $ticket->update([
                        'cases_status' => 'hidden',
                        'email_date' => Carbon::parse($value['date'])->format('Y-m-d H:i:s'),
                        'is_reply' => null
                    ]);
                } else {
                    $ticket->update([
                        'cases_status' => 'handled',
                        'email_date' => Carbon::parse($value['date'])->format('Y-m-d H:i:s'),
                        'is_reply' => 'true'
                    ]);
                }
            } else {
                $users = User::where('role_id', 5)
                    ->where('agent_type', '=', "Parts")
                    ->get();
                $userWithSmallestCount = null;
                $smallestCount = PHP_INT_MAX; // Initialize with the maximum integer value

                foreach ($users as $user) {
                    $count = DirectEmail::where('user_id', $user->id)->count();

                    if ($count < $smallestCount) {
                        $smallestCount = $count;
                        $userWithSmallestCount = $user;
                    }
                }
                $de = DirectEmail::where('threadId', '=', $value['threadId'])->first();
                if ($de) {
                    $de->update([
                        'isHide' => $value['isReply'] == "true" ? "false" : "true"
                    ]);
                } else {
                    DirectEmail::create([
                        'email' => $value['email'],
                        'threadId' => $value['threadId'],
                        'user_id' => $userWithSmallestCount->id,
                        'count' => $value['count'] ?? 0,
                        'email_date' => Carbon::parse($value['date'])->format('Y-m-d H:i:s'),
                    ]);
                }
            }
        }
        return response()->json([
            'result' => $responseData,
        ], 200);
    }
    public function cases(Request $request)
    {
        // 1. FIX: Calculate exact rolling hour boundaries correctly
        $now = \Carbon\Carbon::now();
        $sub24Hours = $now->copy()->subHours(12); // Fixed: 24
        $sub48Hours = $now->copy()->subHours(24); // Fixed: 48

        $userId = $request->user_id;

        // 2. DRY (Don't Repeat Yourself): Create a reusable base query generator
        $getBaseQuery = function () use ($userId) {
            return Ticket::where('user_id', $userId)
                ->whereNotNull('ticket_id')
                ->where('ticket_id', '<>', '')
                ->whereNotNull('email')
                ->whereNotNull('email_date')
                ->where('cases_status', '<>', 'hidden')
                ->where('is_reply', 'true')
                ->where('created_at', '>=', Carbon::parse('2025-06-01')->startOfDay())
                ->with(['direct_emails']);
        };

        $result = [];
        $ticketCount = 100; // Your default fallback
        $cases = $request->cases;

        // 3. Clean if/elseif routing (no need to repeat `$cases != 'open_cases'` everywhere)
        if ($request->created_from == 'AGENT FORM' && $cases != 'open_cases') {

            $query = $getBaseQuery()->where('created_from', 'AGENT FORM');
            $ticketCount = $query->count();
            $result = $query->orderBy('email_date', 'asc')->get();
        } elseif ($cases == 'web_form') {

            $result = Ticket::where('user_id', $userId)
                ->where('created_from', 'WEB FORM')
                // ->whereColumn('created_at', 'updated_at')
                ->where('cases_status', 'handled')
                ->where('is_reply', 'true')
                ->whereNull('email_date')
                ->with(['direct_emails'])
                ->orderBy('created_at', 'asc')
                // ->orderBy('email_date', 'asc') old
                ->where('created_at', '>=', Carbon::parse('2025-06-01')->startOfDay())
                ->orderBy('is_reply', 'desc') // Change to 'asc' or 'desc' depending on desired order
                ->get();
            $ticketCount = 10990; // From your original code

        } elseif ($cases == 'case_file') {

            $query = Ticket::with(['direct_emails'])->orderBy('email_date', 'asc');

            if (filter_var($request->where, FILTER_VALIDATE_EMAIL)) {
                $result = $query->where('email', $request->where)
                    ->where('cases_status', '<>', 'hidden')
                    ->where('status', '<>', 'CLOSED')
                    ->get();
            } else {
                $result = $query->where('ticket_id', $request->where)->get();
            }
            $ticketCount = 10990; // From your original code

        } elseif ($cases == 'open_cases') {

            $query = $getBaseQuery()->whereNotNull('email_date');
            $ticketCount = $query->count();
            $result = $query->orderBy('email_date', 'asc')->get();
        } elseif ($cases == 'over_due') {

            // OVERDUE: Older than 48 hours
            $result = $getBaseQuery()
                ->where('email_date', '<=', $sub48Hours)
                ->orderBy('email_date', 'asc')
                ->get();
        } elseif ($cases == 'due_today') {

            // DUE TODAY: Between 24 and 48 hours old
            $result = $getBaseQuery()
                ->where('email_date', '<=', $sub24Hours)
                ->where('email_date', '>', $sub48Hours)
                ->orderBy('email_date', 'asc')
                ->get();
        } elseif ($cases == 'upcoming_dues') {

            // UPCOMING DUES: Less than 24 hours old
            $result = $getBaseQuery()
                ->where('email_date', '>', $sub24Hours)
                ->orderBy('email_date', 'asc')
                ->get();
        }


        // 4. Return single unified response
        return response()->json([
            'data_count'   => count($result),
            'ticket_count' => $ticketCount,
            'result'       => $result,
        ], 200);
    }
    public function show(Request $request, $id)
    {
        $searchQuery = $request->input('search');

        // Get all column names of the table
        $columns = Schema::getColumnListing('tickets');

        // Start the query builder
        if (isset($searchQuery)) {
            $query = Ticket::query();
        } else {
            $query = Ticket::where('user_id', $id);
        }


        $user = User::where('id', $id)->first();
        if ($searchQuery) {
            // Dynamically add where conditions for each column
            $query->where(function ($query) use ($columns, $searchQuery) {
                foreach ($columns as $column) {
                    if ($searchQuery == 'WARRANTY VALIDATION') {
                        $query->orWhere($column, '=', $searchQuery);
                    } elseif ($searchQuery == 'OPEN WARRANTY') {
                        $query->orWhere([['call_type', '=', 'CF-Warranty Claim'], ['status', '=', 'WARRANTY VALIDATION']]);
                    } elseif ($searchQuery == 'OPEN PARTS') {
                        $query->orWhere([['call_type', '=', 'Parts'], ['status', '=', 'PARTS VALIDATION']]);
                    } elseif ($searchQuery == 'OPEN TECH') {
                        $query->orWhere([['call_type', '=', 'TS-Tech Support'], ['status', '=', 'TECH VALIDATION']]);
                    } elseif ($searchQuery == 'CALLBACK') {
                        $query->orWhere([['call_type', '=', 'Parts'], ['status', '=', 'CALLBACK']]);
                    } elseif ($searchQuery == 'INTERNALS') {
                        $query->orWhere([['call_type', '=', 'Parts'], ['status', '=', 'INTERNALS']]);
                    } elseif ($searchQuery == 'CLOSED') {
                        $query->orWhere([['call_type', '=', 'Parts'], ['status', '=', 'CLOSED']]);
                    } else {
                        if (strlen($searchQuery) < 13 && is_numeric($searchQuery)) {
                            $query->orWhere('id', '=', $searchQuery);
                        } else {
                            $query->orWhere($column, 'like', '%' . $searchQuery . '%');
                        }
                    }
                }
                $query->orWhere('ticket_id', $searchQuery)
                    ->orWhere('phone', $searchQuery);
            });
        }

        if ($request->start && $request->end) {
            $startTime = Carbon::createFromFormat('Y-m-d', $request->start)->startOfDay();
            $endTime = Carbon::createFromFormat('Y-m-d', $request->end)->endOfDay();
            $query->whereBetween('created_at', [$startTime, $endTime]);
        }

        // Add item_number condition if provided
        if ($request->model && !in_array($request->model, ['null', 'undefined'])) {
            $models = explode(',', $request->model);
            $query->whereIn('item_number', $models);
        }

        if ($request->call_type && !in_array($request->call_type, ['null', 'undefined'])) {
            $query->where('call_type', $request->call_type);
        }

        if ($request->status && !in_array($request->status, ['null', 'undefined'])) {
            $query->where('status', $request->status);
        }

        if (in_array($request->status, ['WEB FORM', 'AGENT FORM'])) {
            $query->orWhere('created_from', $request->status);
        }
        if ($user->role_id == 5) {
            if ($searchQuery == 'CLOSED') {
                $query->where('status', '=', 'CLOSED');
            } else {
                if (!isset($searchQuery)) {
                    $query->where('status', '<>', 'CLOSED');
                }
                // $query->where('status','=', 'CLOSED');
            }
            $query->with('pr')->orderBy('updated_at', 'desc');
            $data = $query->get();
        } else {
            // $query->orderBy('is_reply', 'desc')
            // ->orderBy('email_date', 'asc')
            // ->orderByRaw("CASE WHEN status = 'CLOSED' THEN 1 ELSE 0 END ASC")
            // ->orderBy('status', 'asc');
            $query->with('pr')->orderBy('updated_at', 'desc');
            $data = $query->paginate(10);
        }


        return response()->json([
            'result' => $data ?? [],
        ], 200);
    }


    public function get_users()
    {
        $call_type = 'TS-Tech Support';
        $type = '';
        switch ($call_type) {
            case 'Parts':
                $type = 'Parts';
                break;
            case 'CF-Warranty Claim':
                $type = 'Warranty';
                break;
            case 'TS-Tech Support':
                $type = 'Tech';
                break;
            default:
                // Handle default case if needed
        }

        $users = User::where('role_id', 5)
            ->where('agent_type', 'like', "%$type%")
            ->get();
        return response()->json([
            'result' => $users,
        ], 200);
    }

    public function queueing($call_type)
    {
        $map = [
            'Parts' => 'Parts',
            'CF-Warranty Claim' => 'Warranty',
            'TS-Tech Support' => 'Tech',
            'Safety Issue' => 'Safety Issue',
        ];

        $type = $map[$call_type] ?? 'Warranty';

        // Only get eligible users
        $userWithSmallestCount = User::where([
            // ['role_id', '=', $type == "Safety Issue" ? 1 : 5],
            ['agent_type', '=', $type],
            ['remember_token', '=', null],
        ])->withCount(['tickets' => function ($query) {
            $query->whereDate('created_at', Carbon::today()); // ✅ only today’s tickets
        }])
            ->orderBy('tickets_count', 'asc')
            ->first();

        return $userWithSmallestCount?->id;
    }


    public function ticket_creation(Request $request)
    {
        $user = User::where('email', $request->email)->first();
        $auth = Auth::user();

        $validation = $this->getValidation($request->call_type);

        if ((!$user && $request->isHasEmail === true) || (!$user && $request->isHasEmail === 'true')) {
            // $account = $this->createUserAccount($request);
            $data = $this->createTicket($request, $validation);
            $subject = $this->generateSubject($request->call_type, $data->id);

            $this->sendEmailIfNeeded($request, $subject);
            $this->updateTicket($data->id, $subject);
            $ticket = Ticket::where('id', $data->id)->first();
            if ($ticket) {
                $ticket->update([
                    'latest_updated' => Carbon::today()
                ]);
            }
            if ($request->user()) {
                AgentNote::create([
                    'user_id'   => $auth->id,
                    'ticket_id' => $data->id,
                    'message'   => "Primary Number: {$request->phone} Secondary Number: {$request->phone2} {$request->remarks}",
                ]);

                Activity::create([
                    'user_id' => $auth->id,
                    'ticket_id' => $data->id,
                    'type' => 'TICKET CREATED',
                    'message' => json_encode($data)
                ]);
            }


            return response()->json([
                'result' => $data,
                array_merge($request->all(), [
                    // 'user_id' => $account->id,
                    'user_id' => 0,
                ]),
                'ticket_id' => $subject,
            ], 200);
        } else {
            $data = $this->createTicket($request, $validation);
            $subject = $this->generateSubject($request->call_type, $data->id);

            $this->sendEmailIfNeeded($request, $subject);
            $this->updateTicket($data->id, $subject);

            if ($request->user()) {
                $ticket = Ticket::where('id', $data->id)->first();
                if ($ticket) {
                    $ticket->update([
                        'latest_updated' => Carbon::today()
                    ]);
                }
                AgentNote::create([
                    'user_id' => $auth->id,
                    'ticket_id' => $data->id,
                    'message'   => "Primary Number: {$request->phone} Secondary Number: {$request->phone2} {$request->remarks}",
                ]);
                Activity::create([
                    'user_id' => $auth->id,
                    'ticket_id' => $data->id,
                    'type' => 'TICKET CREATED',
                    'message' => json_encode($data)
                ]);
            }


            // $account = $this->createUserAccount($request);
            return response()->json([
                'result' => $data,
                'ticket_id' => $subject,
            ], 200);
        }
    }

    private function formatPhoneNumber($phone)
    {
        $cleaned = preg_replace('/[^0-9]/', '', $phone);
        if (strlen($cleaned) === 10) {
            return preg_replace("/^(\d{3})(\d{3})(\d{4})$/", "($1) $2-$3", $cleaned);
        }
        return $phone;
    }

    public function manual_send_lacking_information($request)
    {
        $fileLabels = [
            'readable_serial_section' => 'Readable Serial Number',
            'bill_of_sale'            => 'Bill of Sale / Purchase Receipt',
            'defect_issue'            => 'Photo or Video of the Defect'
        ];

        $tickets = Ticket::where('id', '=', $request->ticket_id)->get();

        $googleScriptUrl = 'https://script.google.com/macros/s/AKfycbxPA9n7MGp1XZ2XzfmUhFramVV6j2S8goavJ15Ezcl7GN_rWUqgTE3xIIkc4bF6TMff/exec';
        $emailsSent = 0;
        $call_type = match ($request->call_type) {
            'CF-Warranty Claim' => 'warranty',
            'Parts'             => 'parts',
            default             => 'safety_issue',
        };
        // $lackingsValues = implode(',', $request->lackings);

        foreach ($tickets as $ticket) {

            //  return router.visit(`/resolution/${call_type}/${encodeBase64Id(formData.ticket_id)}`)
            // $uploadLink = "https://curtis-international.com/resolution/search/" . $ticket->ticket_id . "?tab=upload&lackings=" . urlencode($lackingsValues) . '&notes=' . $request->notes;
            $encodedId = base64_encode($ticket->ticket_id);
            $uploadLink = "https://curtis-international.com/resolution/" . $call_type . "/" .  $encodedId;
            $logoUrl = "https://curtis-international.com/images/logo.png";
            // 1. Build the missing files HTML list
            $missingFilesHtml = '';
            if (!empty($request->lackings) && is_array($request->lackings)) {
                $missingFilesHtml = "<p>Specifically, we are missing the following:</p><ul style='background-color: #f8f9fa; padding: 15px 15px 15px 35px; border-radius: 5px;'>";
                $missingFilesHtml .=  "<li style='margin-bottom: 8px; color: #dc3545;'><strong>" . "Detailed explaination" . "</strong></li>";
                $missingFilesHtml .=  "<li style='margin-bottom: 8px; color: #dc3545;'><strong>" . "Complete the " . $request->call_type . " form." . "</strong></li>";
                foreach ($request->lackings as $rawName) {
                    $cleanName = $fileLabels[$rawName] ?? $rawName;
                    $missingFilesHtml .= "<li style='margin-bottom: 8px; color: #dc3545;'><strong>" . htmlspecialchars($cleanName) . "</strong></li>";
                }
                $missingFilesHtml .= "</ul>";
            }

            // 2. Build the Notes HTML (New Addition)
            $notesHtml = '';
            if (!empty($request->notes)) {
                // nl2br converts standard line breaks from the textarea into HTML <br> tags
                $safeNotes = nl2br(htmlspecialchars($request->notes));
                $notesHtml = "
            <div style='background-color: #f0f8ff; padding: 15px; border-left: 4px solid #0056b3; margin-top: 20px; border-radius: 4px;'>
                <p style='margin-top: 0; margin-bottom: 8px; color: #0056b3;'><strong>Message from our team:</strong></p>
                <p style='margin: 0; font-style: italic;'>" . $safeNotes . "</p>
            </div>";
            }

            // 3. Construct the HTML Body
            $htmlBody = '
<div style="font-family: Arial, sans-serif; color: #333; max-width: 600px; margin: 0 auto; border: 1px solid #e0e0e0; border-radius: 8px; padding: 25px;">
    
    <div style="text-align: center; margin-bottom: 20px;">
        <img src="' . $logoUrl . '" alt="Company Logo" style="max-width: 150px; height: auto; border: none; outline: none;">
    </div>

    <h2 style="color: #0056b3;">Action Required: Missing Information</h2>
    <p>Hi there,</p>
    <p>We are reviewing your ticket (<strong>#' . $ticket->id . '</strong>), but we noticed there are some missing photos required for validation.</p>
    
    ' . $missingFilesHtml . '
    
    ' . $notesHtml . '
    
    <div style="text-align: center; margin: 30px 0;">
        <a href="' . $uploadLink . '" style="background-color: #28a745; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 5px; font-weight: bold;">Upload Missing Photos</a>
    </div>
    
    <p style="color: #856404; background-color: #fff3cd; padding: 15px; border-left: 4px solid #ffc107;">
        <strong>Important:</strong> Please provide these within the next 7 days, or your ticket will be closed.
    </p>
    
</div>';

            // 4. Trigger the Google Apps Script
            $httpResponse = Http::asForm()->post($googleScriptUrl, [
                'recipient' => $ticket->email,
                'subject'   => $ticket->ticket_id,
                'body'      => $htmlBody
            ]);

            if ($httpResponse->successful()) {
                $emailsSent++;
            }
        }

        return Activity::create([
            'user_id' => Auth::id(),
            'ticket_id' => $request->ticket_id,
            'message' => 'SENT LACKING INFORMATION',
            'type' => 'SENT LACKING INFORMATION',
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'item_number'   => 'nullable|string',
            'phone'         => 'required|string',
            'fname'         => 'nullable|string',
            'lname'         => 'nullable|string',
            'email'         => 'nullable|email',
            'remarks'       => 'required|string',
            'isCreatedFrom' => 'nullable|string',
            'call_type'     => 'nullable|string',
        ]);

        $hasEmail = !empty($validated['email']);
        $isReferral = ($request->input('call_type') === 'Refer to Website/Webform');

        if ($hasEmail && !$isReferral) {
            $validation = $this->getValidation($request->call_type);
            $ticket = $this->createTicket($request, $validation);
            $subject = $this->generateSubject($request->call_type, $ticket->id);
            $this->updateTicket($ticket->id, $subject);
            $this->sendEmailIfNeeded($request, $subject);
        } else {
            $ticket = Ticket::create($validated);
            if ($hasEmail) {
                Mail::to($validated['email'])->send(new AIReferWebForm());
            }
        }

        return response()->json([
            'data'    => $ticket,
            'status'  => 'success',
            'message' => 'Ticket created successfully.',
        ], 200);
    }

    private function getValidation($callType)
    {
        switch ($callType) {
            case 'Parts':
                return 'PARTS VALIDATION';
            case 'CF-Warranty Claim':
                return 'WARRANTY VALIDATION';
            case 'Safety Issue':
                return 'SAFETY ISSUE VALIDATION';
            case 'TS-Tech Support':
                return 'TECH VALIDATION';
            default:
                return $callType;
        }
    }

    private function createUserAccount($request)
    {
        return User::create([
            'name' => $request->fname ?? '' . ' ' . $request->lname ?? '',
            'email' => $request->email ?? '',
            'password' => Hash::make('12345678'),
            'role_id' => '2',
            'address' => $request->address ?? '',
            'city' => $request->city ?? '',
            'zip_code' => $request->zip_code ?? '',
            'country' => $request->country ?? '',
        ]);
    }

    private function createTicket($request, $validation)
    {
        return Ticket::create(array_merge($request->all(), [
            'user_id' => $this->queueing($request->call_type),
            'call_type' => $request->call_type ?? 'CF-Warranty Claim',
            'status' => $validation,
            'cases_status' => 'handled'
        ]));
    }

    private function generateSubject($callType, $ticketId)
    {
        $idLength = strlen($ticketId);
        $leadingZeros = str_repeat('0', 6 - $idLength);
        $id = date("dmy") . $leadingZeros . $ticketId;

        switch ($callType) {
            case 'Parts':
                return 'PS' . $id;
            case 'Safety Issue':
                return 'SI' . $id;
            case 'CF-Warranty Claim':
                return 'CF' . $id;
            case 'TS-Tech Support':
                return 'TS' . $id;
            case 'General Inquiry':
                return '';
            default:
                return $callType === null ? 'CF' . $id : '';
        }
    }

    private function updateTicket($ticketId, $subject)
    {
        $ticket = Ticket::where('id', $ticketId)->first();
        if ($ticket) {
            $ticket->update(['ticket_id' => $subject]);
            if ($ticket->ticket_id === null) {
                $ticket->update(['ticket_id' => $subject]);
            }
        }
    }

    private function sendEmailIfNeeded($request, $subject)
    {
        if ($request->isSendEmail == 'true' || $request->isSendEmail == true || $request->email && $request->isSendEmail) {
            if ($request->call_type == 'CF-Warranty Claim') {
                $et = EmailTemplate::where('id', 64)->first();
                $body = $et->template_text;
                $this->send_warranty_email($request->email, $subject, $body);
            } else if ($request->call_type == 'Safety Issue') {
                $et = EmailTemplate::where('id', 68)->first();
                $body = $et->template_text;
                $this->send_warranty_email($request->email, $subject, $body);
            } else if ($request->call_type == 'Parts') {
                $et = EmailTemplate::where('id', 63)->first();
                $body = $et->template_text;
                $this->send_parts_email($request->email, $subject, $body);
            }
        }
    }



    public function create_ticket_close(Request $request)
    {
        $user = User::where('email', $request->email)->first();
        $account = [];


        // $validation = '';
        // switch ($request->call_type) {
        //     case 'Parts':
        //         $validation = 'PARTS VALIDATION';
        //         break;
        //     case 'CF-Warranty Claim':
        //         $validation = 'WARRANTY VALIDATION';
        //         break;
        //     case 'TS-Tech Support':
        //         $validation = 'TECH VALIDATION';
        //         break;
        //     default:
        //         $validation = $request->call_type;
        //         break;
        // }

        if ((!$user) && $request->isHasEmail == true || (!$user) && $request->isHasEmail == 'true') {
            // $account = User::create([
            //     'name' => $request->fname . ' ' . $request->lname,
            //     'email' => $request->email,
            //     'password' => Hash::make('12345678'),
            //     'role_id' => '2',
            //     'address' => $request->address,
            //     'city' => $request->city,
            //     'zip_code' => $request->zip_code,
            //     'country' => $request->country,
            // ]);

            $data = Ticket::create(array_merge($request->all(), [
                'user_id' => $this->queueing($request->call_type),
                'status' => 'CLOSED',
                'reason_to_close' => $request->reason,
                'cases_status' => 'handled',
            ]));

            // Activity::create([
            //     'user_id' => $request->user['id'],
            //     'ticket_id' => $data->id,
            //     'type' => 'TICKET CREATED',
            //     'message' => json_encode($data)
            // ]);

            Activity::create([
                'user_id' => $request->user['id'],
                'ticket_id' => $data->id,
                'type' => 'TICKET CLOSED',
                'message' => $request->reason
            ]);

            $subject = '';
            $idLength = strlen($data->id);
            $leadingZeros = str_repeat('0', 6 - $idLength); // Calculate the number of leading zeros needed
            $id = date("dmy") . $leadingZeros . $data->id;

            if ($request->call_type == 'Parts') {
                $subject = 'PS' . $id;
            } else if ($request->call_type == 'CF-Warranty Claim') {
                $subject = 'CF' . $id;
            } else if ($request->call_type == 'TS-Tech Support') {
                $subject = 'TS' . $id;
            } else if ($request->call_type == 'General Inquiry') {
                // $subject = 'GI' . $id;
                $subject = '';
            } else {
                // $subject = 'ETC' . $id;
            }

            $t = Ticket::where('id', $data->id)->first();
            $t->update([
                'ticket_id' => $subject,
            ]);

            $ticket = Ticket::where('id', $data->id)->first();
            if ($ticket) {
                $ticket->update([
                    'latest_updated' => Carbon::today()
                ]);
            }
            AgentNote::create([
                'user_id' => Auth::user()->id,
                'ticket_id' => $data->id,
                'message'   => "Primary Number: {$request->phone} Secondary Number: {$request->phone2} {$request->remarks}",
            ]);
            if ($request->isSendEmail == 'true' || $request->isSendEmail == true || $request->email && $request->isSendEmail) {

                if ($request->call_type == 'CF-Warranty Claim' || $request->call_type == 'Safety Issue') {
                    $this->send_warranty_email($request->email, $subject, $request->body);
                } else if ($request->call_type == 'Parts') {
                    $this->send_parts_email($request->email, $subject, $request->body);
                }
            }

            return response()->json([
                'result' => $data,
                array_merge($request->all(), [
                    'user_id' => 0,
                ]),
                'ticket_id' => $subject
            ], 200);
        } else {
            $data = Ticket::create(array_merge($request->all(), [
                'user_id' => $this->queueing($request->call_type),
                'status' => 'CLOSED',
                'reason_to_close' => $request->reason,
                'cases_status' => 'handled'
            ]));


            Activity::create([
                'user_id' => Auth::user()->id,
                'ticket_id' => $data->id,
                'type' => 'TICKET CLOSED',
                'message' => $request->reason
            ]);


            $subject = '';
            $idLength = strlen($data->id);
            $leadingZeros = str_repeat('0', 6 - $idLength); // Calculate the number of leading zeros needed
            $id = date("dmy") . $leadingZeros . $data->id;

            if ($request->call_type == 'Parts') {
                $subject = 'PS' . $id;
            } else if ($request->call_type == 'CF-Warranty Claim') {
                $subject = 'CF' . $id;
            } else if ($request->call_type == 'TS-Tech Support') {
                $subject = 'TS' . $id;
            } else if ($request->call_type == 'General Inquiry') {
                // $subject = 'GI' . $id;
                $subject = '';
            } else {
                // $subject = 'ETC' . $id;
                $subject = '';
            }

            $t = Ticket::where('id', $data->id)->first();
            $t->update([
                'ticket_id' => $subject,
                'latest_updated' => Carbon::today()
                // 'status' => ($request->call_type == 'General Inquiry' || $request->call_type == 'Others') ? 'CLOSED' : $request->status
            ]);


            $account = User::where('email', '=', $t->email)->first();
            AgentNote::create([
                'user_id' => Auth::user()->id,
                'ticket_id' => $data->id,
                'message'   => "Primary Number: {$request->phone} Secondary Number: {$request->phone2} {$request->remarks}",
            ]);

            if ($request->isSendEmail == 'true' || $request->isSendEmail == true  || $request->email && $request->isSendEmail) {
                if ($request->call_type == 'CF-Warranty Claim' || $request->call_type == 'Safety Issue') {
                    $this->send_warranty_email($request->email, $subject, $request->body);
                } else if ($request->call_type == 'Parts') {
                    $this->send_parts_email($request->email, $subject, $request->body);
                }
            }

            return response()->json([
                'result' => $data,
                'ticket_id' => $subject
            ], 200);
        }
    }
}
