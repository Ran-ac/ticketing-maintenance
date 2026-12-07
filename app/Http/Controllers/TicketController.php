<?php

namespace App\Http\Controllers;

use App\Models\Clinics;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use App\Models\TicketLog;
use App\Models\ticketAssigned;
use Illuminate\Support\Facades\Storage;
use App\Models\TicketHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;


class TicketController extends Controller
{

    public function fetchClinicalTicketData(Request $request)
    {
        $columns = [
            'ticket.id',                         
            'ticket.ticket_type',                 
            'ticket.type_of_concern',             
            'clinics.name',                       
            'ticket.type_equipment_or_machine',   
            'ticket.equipment_or_machine_brand',  
            'ticket.serial_number',               
            'ticket.concern_description',         
            'ticket.status',                      
            'reporter.name',                      
            'ticket.email',                       
            null,                                 
            'ticket.created_at',                  
            'ticket.file',                        
            null,                                 
            null,                                 
        ];

        $orderColumnIndex = (int) $request->input('order.0.column', 0);
        $orderDir = $request->input('order.0.dir', 'asc') === 'desc' ? 'desc' : 'asc';
        $searchValue = trim((string) $request->input('search.value', ''));
        $perPage = max(1, (int) $request->input('length', 5));
        $start = max(0, (int) $request->input('start', 0));

        $user = auth()->user();
        $base = Ticket::query()
            ->whereIn('ticket.ticket_type', [
                'GAOC - Maintenance IR Form',
                'Novodental - Maintenance IR Form',
            ])
            ->when(
                !in_array($user->role, ['superadmin', 'Maintenance']),
                fn ($q) => $q->where(function ($q) use ($user) {
                    $q->where('ticket.clinics_id', $user->clinics_id)
                    ->orWhere('ticket.reported_by', $user->id);
                })
            );

        $recordsTotal = (clone $base)->count();

        $query = (clone $base)
            ->with('assignees')
            ->leftJoin('users as reporter', 'reporter.id', '=', 'ticket.reported_by')
            ->leftJoin('clinics', 'clinics.id', '=', 'ticket.clinics_id')
            ->select('ticket.*', 'reporter.name as reported_name', 'clinics.name as branch')
            ->addSelect([
                'latest_remark' => TicketLog::select('remarks')
                    ->whereColumn('ticket_logs.ticket_id', 'ticket.id')
                    ->whereNotNull('remarks')
                    ->where('remarks', '!=', '')
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->limit(1),
            ])
            ->when(
                $request->filled('type_of_concern'), 
                fn ($q) => $q->where('ticket.type_of_concern', $request->type_of_concern)
            )
            ->when($searchValue !== '', function ($q) use ($searchValue) {
                $q->where(function ($q) use ($searchValue) {
                    $like = "%{$searchValue}%";

                    $q->where('ticket.type_of_concern', 'like', $like)
                    ->orWhere('ticket.ticket_type', 'like', $like)
                    ->orWhere('ticket.type_equipment_or_machine', 'like', $like)
                    ->orWhere('ticket.equipment_or_machine_brand', 'like', $like)
                    ->orWhere('ticket.concern_description', 'like', $like)
                    ->orWhere('ticket.status', 'like', $like)
                    ->orWhere('ticket.assigned_by', 'like', $like)
                    ->orWhere('ticket.serial_number', 'like', $like)
                    ->orWhere('reporter.name', 'like', $like)
                    ->orWhereHas('logs', fn ($lq) => $lq->where('remarks', 'like', $like))
                    ->orWhere('clinics.name', 'like', $like)
                    ->orWhereHas(
                        'assignees',
                        fn ($aq) => $aq->where('users.name', 'like', $like)
                    );

                    if (strtolower($searchValue) === 'unassigned') {
                        $q->orWhereDoesntHave('assignees');
                    }
                });
            });

        $recordsFiltered = (clone $query)->count();

        if (isset($columns[$orderColumnIndex])) {
            $query->orderBy($columns[$orderColumnIndex], $orderDir);
        }

        $tickets = $query
            ->skip($start)
            ->take($perPage)
            ->get()
            ->map(function ($ticket) {
                $ticket->assignees = $ticket->assignees
                    ->map(fn ($assignee) => [
                        'id' => $assignee->id,
                        'name' => $assignee->name,
                    ])
                    ->toArray();

                return $ticket;
            });

        return response()->json([
            'draw' => (int) $request->input('draw', 1),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $tickets,
        ]);
    }




        public function fetchOfficeTicketData(Request $request)
        {
            $columns = [
                'ticket.id',
                'ticket.type_of_concern',
                'branch',
                'ticket.type_equipment_or_machine',
                'ticket.equipment_or_machine_brand',
                'ticket.serial_number',
                'ticket.concern_description',
                'ticket.reported_by',
                'ticket.email',
                'ticket.status',
                'ticket.file',
                'assigned_name',
                'ticket.created_at'
            ];

            $orderColumnIndex = $request->input('order.0.column', 0);
            $orderDir = $request->input('order.0.dir', 'asc');
            $searchValue = $request->input('search.value', '');
            $perPage = $request->input('length', 5);
            $start = $request->input('start', 0);

            $user = auth()->user();

    $query = Ticket::query()
        ->with('assignees')
        ->leftJoin('users as reporter', 'reporter.id', '=', 'ticket.reported_by')
        ->leftJoin('clinics', 'clinics.id', '=', 'ticket.clinics_id')
        ->select(
            'ticket.*',
            'reporter.name as reported_name',
            'clinics.name as branch'
        )
        ->where(function ($q) {
            $q->where('ticket.ticket_type', 'GSS - Maintenance IR Form')
                ->orWhere('ticket.ticket_type', 'GGC Offices - Maintenance IR Form');
        });

    // Non-superadmin: show tickets from their own clinic, OR tickets they created themselves
    if ($user->role !== 'superadmin') {
        $query->where(function ($q) use ($user) {
            $q->where('ticket.clinics_id', $user->clinics_id)
            ->orWhere('ticket.reported_by', $user->id);
        });
    }

        // FILTER BY TYPE OF CONCERN
        if ($request->filled('type_of_concern')) {
            $query->where('ticket.type_of_concern', $request->type_of_concern);
        }

            // SEARCH
            if (!empty($searchValue)) {
                $query->where(function ($q) use ($searchValue) {
                    $q->where('ticket.type_of_concern', 'like', "%{$searchValue}%")
                        ->orWhere('ticket.type_equipment_or_machine', 'like', "%{$searchValue}%")
                        ->orWhere('ticket.equipment_or_machine_brand', 'like', "%{$searchValue}%")
                        ->orWhere('ticket.concern_description', 'like', "%{$searchValue}%")
                        ->orWhere('assigned.name', 'like', "%{$searchValue}%")
                        ->orWhere('clinics.name', 'like', "%{$searchValue}%");
                });
            }

            if (isset($columns[$orderColumnIndex])) {
                $query->orderBy($columns[$orderColumnIndex], $orderDir);
            }

            $recordsTotal = Ticket::count();
            $recordsFiltered = $query->count();

            $tickets = $query->skip($start)
                ->take($perPage)
                ->get();

            return response()->json([
                'draw' => intval($request->input('draw', 1)),
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data' => $tickets
            ]);
        }


    public function taskAssign(Request $request)
    {
        $validated = $request->validate([
            'ticket_id'  => 'required|exists:ticket,id',
            'user_ids'   => 'required|array',
            'user_ids.*' => 'exists:users,id'
        ]);

        try {
            $ticket = Ticket::with('assignees')->findOrFail($validated['ticket_id']);

            $newUsers = User::whereIn('id', $validated['user_ids'])->get(['id', 'name', 'role']);

            $oldAssignees  = $ticket->assignees->pluck('name')->join(', ') ?: 'Unassigned';
            $newAssignees  = $newUsers->pluck('name')->join(', ');
            $toPurchasing  = $newUsers->contains('role', 'purchasing');

            $syncData = [];
            foreach ($newUsers as $u) {
                $syncData[$u->id] = [
                    'assigned_at' => now(),
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ];
            }

            DB::transaction(function () use ($ticket, $syncData, $oldAssignees, $newAssignees, $toPurchasing) {
                $ticket->assignees()->sync($syncData);

                TicketLog::create([
                    'ticket_id' => $ticket->id,
                    'user_id'   => auth()->id(),
                    'action'    => $toPurchasing ? 'sent_to_purchasing' : 'assigned',
                    'old_value' => $oldAssignees,
                    'new_value' => $newAssignees,
                    'remarks'   => $toPurchasing ? 'Ticket sent to Purchasing' : null,
                ]);
            });

            return response()->json([
                'success' => true,
                'message' => 'Users assigned successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function getUsersByDepartment($departmentId)
    {
        $users = User::whereIn('id', function ($query) use ($departmentId) {
                $query->select('user_id')
                    ->from('user_department')
                    ->where('department_id', $departmentId);
            })
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json($users);
    }

    public function updateStatus(Request $request, $id)
    {
        $ticket = Ticket::findOrFail($id);

        $request->validate([
            'status'  => 'required|in:Pending,On hold,For Approval,Done',
            'remarks' => 'nullable|string',
        ]);

        $newStatus = $request->status;
        $oldStatus = $ticket->status;

        // Statuses that require remarks
        if (in_array($newStatus, ['On hold', 'For Approval']) && !$request->filled('remarks')) {
            return response()->json([
                'message' => 'Remarks are required for this status.'
            ], 422);
        }

        if ($newStatus === 'For Approval' && $oldStatus !== 'Pending') {
            return response()->json([
                'message' => 'Ticket must be Pending before it can be sent for approval.'
            ], 422);
        }

        if ($newStatus === 'Done') {
            if (auth()->user()->role !== 'fdo') {
                return response()->json(['message' => 'Unauthorized'], 403);
            }

            if ($oldStatus !== 'For Approval') {
                return response()->json([
                    'message' => 'Ticket must be For Approval before it can be marked Done.'
                ], 422);
            }

            $ticketAssigned = TicketAssigned::where('ticket_id', $ticket->id)->first();

            if ($ticketAssigned) {
                $ticket->resolved_by = $ticketAssigned->user_id;
            }

            $ticket->resolved_at = now();
        }

        $ticket->status = $newStatus;
        $ticket->save();
                                    
        TicketLog::create([
            'ticket_id' => $ticket->id,
            'user_id'   => auth()->id(),
            'action'    => 'status_changed',
            'old_value' => $oldStatus,
            'new_value' => $newStatus,
            'remarks'   => $request->remarks,
        ]);
        return response()->json(['success' => true]);
    }
            


        public function index_clinics()
        {
            $users = User::where('role', 'Maintenance')->select('id', 'name')->get();
            $departments = Department::whereIn('name', ['Maintenance', 'Purchasing Department', 'GTI Department'])->orderBy('name')->get();
            $ticket = Ticket::with('resolvedBy')->get();

            return view('ticket.index_clinics', compact('ticket', 'users', 'departments'));
        }

        public function index_offices()
        {
            $users = User::select('id', 'name')
                ->where('role', 'Maintenance')
                ->get();
            
            $ticket = Ticket::all();

            return view('ticket.index_offices', compact('ticket', 'users'));
        }

        // Add this new method
        public function get_maintenance_users()
        {
            $users = User::select('id', 'name')
                ->where('role', 'Maintenance')
                ->get();
            
            return response()->json($users);
        }


        public function createGAOC()
        {
            $clinic = Clinics::all();
            $user = User::all();
            return view('ticket.ticket-form.gaoc-form',compact('clinic','user'));
        }

        public function createNOVO()
        {
            $clinic = Clinics::all();
            $user = User::all();
            return view('ticket.ticket-form.novo-form',compact('clinic','user'));
        }

        public function createGSS()
        {
            $clinic = Clinics::all();
            $user = User::all();
            return view('ticket.ticket-form.gss-form',compact('clinic','user'));
        }

        public function createGCC()
        {
            $clinic = Clinics::all();
            $user = User::all();
            return view('ticket.ticket-form.ggc-form',compact('clinic','user'));
        }

    public function complete($id)
    {
        // Server-side check: never trust the hidden button
        if (auth()->user()->role !== 'purchasing') {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $ticket = Ticket::with('assignees')->findOrFail($id);

        // Assign to specific user (ID 2) instead of all superadmins
        $assignee = User::where('id', 2)
            ->where('role', 'superadmin')
            ->first(['id', 'name']);

        if (!$assignee) {
            return response()->json(['message' => 'Assignee not found.'], 422);
        }

        $oldAssignees = $ticket->assignees->pluck('name')->join(', ') ?: 'Unassigned';
        $newAssignees = $assignee->name;

        // Same pivot columns your taskAssign() uses
        $syncData = [
            $assignee->id => [
                'assigned_at' => now(),
                'created_at'  => now(),
                'updated_at'  => now(),
            ],
        ];

        DB::transaction(function () use ($ticket, $syncData, $oldAssignees, $newAssignees) {
            $ticket->assignees()->sync($syncData);

            TicketLog::create([
                'ticket_id' => $ticket->id,
                'user_id'   => auth()->id(),
                'action'    => 'assigned',
                'old_value' => $oldAssignees,
                'new_value' => $newAssignees,
                'remarks'   => 'Completed by Purchasing, sent to ' . $newAssignees,
            ]);
        });

        return response()->json(['success' => true]);
    }


        public function store(Request $request)
        {
            $user_branch = auth()->user()->branch;
            $user_email = auth()->user()->email;

            try {
                $request->validate([
                    'ticket_type'                => 'required|string|max:255',
                    'type_equipment_or_machine'  => 'nullable|string|max:255',
                    'equipment_or_machine_brand' => 'nullable|string|max:255',
                    'serial_number'              => 'required|string|max:255',
                    'concern_description'        => 'required|string|max:255',
                    'file'                       => 'nullable|file|mimes:jpg,jpeg,png,pdf',
                ]);

            } catch (ValidationException $e) {
                return response()->json([
                    'success' => false,
                    'errors'  => $e->errors()
                ], 422);
            }

            $filePath = null;
            if ($request->hasFile('file')) {
                $filePath = $request->file('file')->store('tickets', 'public');
            }

            $ticket = Ticket::create([
                'ticket_type'                => $request->ticket_type,
                'type_of_concern'            => $request->type_of_concern,
                'clinics_id'                 => $user_branch,
                'type_equipment_or_machine'  => $request->type_equipment_or_machine,
                'equipment_or_machine_brand' => $request->equipment_or_machine_brand,
                'serial_number'              => $request->serial_number,
                'concern_description'        => $request->concern_description,
                'reported_by'                => auth()->id(),
                'email'                      => $user_email,
                'status'                     => 'Pending',
                'file'                       => $filePath,
                'assigned_by'                => null,
                'resolved_by'                => null, // Remove if nullable is set in migration
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Ticket created successfully',
                'data'    => $ticket
            ]);
        }



        public function editGAOC(String $id)
        {
            $ticket = Ticket::find($id);
            $user = User::select('id', 'name')->get();
            $clinic = Clinics::select('id', 'name')->get();


            return view('ticket.edit-ticket-form.gaoc-form', compact('ticket', 'user', 'clinic'));
        }

    public function update(Request $request)
    {

        try {
            $request->validate([
                'type_of_concern' => 'required|string|max:255',
                'branch_id' => 'nullable|exists:clinics,id',
                'equipment_or_machine' => 'required|string|max:255',
                'equipment_or_machine_brand' => 'required|string|max:255',
                'serial_number' => 'required|string|max:255',
                'concern_description' => 'required|string|max:255',
                'email' => 'required|email|max:255',
                'file' => 'nullable|file|mimes:jpg,jpeg,png,pdf',
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'errors' => $e->errors()
            ], 422);
        }

        // Find the ticket by ID
        $ticket = Ticket::findOrFail($request->id);

        // Keep old file by default
        $filePath = $ticket->file;

        // Check if new file is uploaded
        if ($request->hasFile('file')) {
            // Store new file and replace old file path
            $filePath = $request->file('file')->store('tickets', 'public');
        }

        // Update the ticket, only changing fields if new values are present
        $ticket->update([
            'type_of_concern' => $request->type_of_concern,
            'clinics_id' => $request->branch_id,
            'equipment_or_machine' => $request->equipment_or_machine,
            'equipment_or_machine_brand' => $request->equipment_or_machine_brand,
            'serial_number' => $request->serial_number,
            'concern_description' => $request->concern_description,
            'email' => $request->email,
            'status' => 'Pending',
            'file' => $filePath, // update only if new file uploaded
            'assigned_by' => null
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Ticket updated successfully',
            'data' => $ticket
        ]);
    }


    public function history($id)
    {
        $history = TicketLog::with('user:id,name')
            ->where('ticket_id', $id)
            ->latest()
            ->get()
            ->map(fn ($log) => [
                'action'     => $log->action,
                'old_value'  => $log->old_value,
                'new_value'  => $log->new_value,
                'remarks'    => $log->remarks,
                'created_at' => $log->created_at,
                'user_name'  => $log->user->name ?? null,
            ]);

        return response()->json($history);
    }


    public function destroy(String $id)
    {
        $ticket = Ticket::find($id);

            if (!$ticket) {
                return response()->json(['error' => 'Ticket not found'], 404);
            }
        
            $ticket->delete();
            return response()->json(['success' => 'Ticket deleted successfully!']);
    }
}
