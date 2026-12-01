<?php

namespace NextDeveloper\Support\Services;

use Illuminate\Http\Exceptions\HttpResponseException;
use NextDeveloper\Commons\Common\Enums\GenericErrorCodes;
use NextDeveloper\Commons\Helpers\DatabaseHelper;
use NextDeveloper\Commons\Helpers\ObjectHelper;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use NextDeveloper\IAM\Database\Models\Accounts;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\Support\Database\Models\SlaPolicies;
use NextDeveloper\Support\Database\Models\Tickets;
use NextDeveloper\Support\Services\AbstractServices\AbstractTicketsService;

/**
 * This class is responsible from managing the data for Tickets
 *
 * Class TicketsService.
 */
class TicketsService extends AbstractTicketsService
{
    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE

    /**
     * Privileged ticket write used by lifecycle Actions (status/assignment/SLA/routing).
     *
     * These Actions have already authorized the operation at the action level and often run
     * in contexts that cannot pass the model's per-record policy: the elevated admin lacks
     * support ops, and SLA/routing jobs run with no current user at all. bypassRolesCheck
     * short-circuits the TicketsObserver policy while the observer's domain events still fire
     * (so NATS/live-sync keep working); runAsAdmin gives observer listeners a valid identity.
     *
     * @param  array<string, mixed>  $data
     */
    public static function privilegedUpdate(Tickets $ticket, array $data): void
    {
        UserHelper::runAsAdmin(function () use ($ticket, $data): void {
            UserHelper::bypassRolesCheck(true);

            try {
                $ticket->update($data);
            } finally {
                UserHelper::bypassRolesCheck(false);
            }
        });
    }

    public static function update($id, array $data)
    {
        // time_spent is calculated automatically; never accept it from the client.
        if (array_key_exists('time_spent', $data)) {
            unset($data['time_spent']);
        }

        $data = self::normalizeCategory($data);
        $data = self::resolveObject($data);
        $data = self::dropKindWhenUnsupported($data);

        $ticket = parent::update($id, $data);

        // A tag can be added after creation too (e.g. an agent re-tags an existing
        // ticket as a bug report) - the job self-guards on tag presence and on
        // already having filed, so it's safe to dispatch unconditionally here as
        // well, mirroring create() below.
        self::fileBugReport($ticket);

        return $ticket;
    }

    public static function create(array $data)
    {
        $data = self::resolveSeekerAccount($data);
        $data = self::normalizeCategory($data);
        $data = self::resolveObject($data);
        $data = self::applySlaDueDates($data);
        $data = self::dropKindWhenUnsupported($data);

        $ticket = parent::create($data);

        if ($ticket->common_category_id) {
            TicketWorkflowService::autoRoute($ticket);
        }

        // Customer bug reports (tagged with config('support.bug_report_tag') in the
        // main app) get auto-filed as a GitHub issue.
        self::fileBugReport($ticket);

        return $ticket;
    }

    /**
     * Files a customer bug report as a GitHub issue. The job belongs to the host application;
     * an application that does not ship it does not file, rather than failing a write that has
     * already been committed.
     */
    private static function fileBugReport(Tickets $ticket): void
    {
        $job = '\App\Jobs\Support\CreateGithubIssueForCustomerBugReportJob';

        if (class_exists($job)) {
            $job::dispatch($ticket);
        }
    }

    /**
     * A ticket can be opened on a record (fixlean: the station card an error card is about). The
     * API names it by object_type - the model class or its public Vendor\Package\Model form - and
     * uuid; the columns hold the class and the internal id. The caller has to be able to see the
     * record. Sending object_id as null detaches it.
     *
     * Integer ids from internal callers are stored as given.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function resolveObject(array $data): array
    {
        if (! array_key_exists('object_id', $data)) {
            if (array_key_exists('object_type', $data)) {
                self::refuse('object_id', 'object_id is required with object_type.');
            }

            return $data;
        }

        if ($data['object_id'] === null) {
            $data['object_type'] = null;

            return $data;
        }

        if (is_int($data['object_id'])) {
            return $data;
        }

        if (! is_string($data['object_id']) || ! Str::isUuid($data['object_id'])) {
            self::refuse('object_id', 'object_id must be a uuid.');
        }

        $class = ObjectHelper::getModelClass($data['object_type'] ?? null);

        if (! $class) {
            self::refuse('object_type', 'object_type must name a model, for example NextDeveloper\Fixlean\StationCards.');
        }

        $object = $class::where('uuid', $data['object_id'])->first();

        if (! $object) {
            self::refuse('object_id', 'object_id must be the id of an existing record you can see.');
        }

        $data['object_type'] = $class;
        $data['object_id'] = $object->id;

        return $data;
    }

    private static function refuse(string $field, string $message): never
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Validation failed. Please fix the values you are providing and try again.',
            'code' => GenericErrorCodes::VALIDATION_FAILED,
            'errors' => [$field => [$message]],
        ], 422));
    }

    /**
     * Ticket lifecycle operations run synchronously instead of being queued as Actions:
     * an agent flipping a status waited on a worker before the change became visible.
     * Everything here is a short database write plus an event fire, so it belongs in the
     * request. Unknown actions still fall through to the generated (queued) dispatcher.
     *
     * @param  string  $objectId  ticket uuid
     * @param  string  $action  action slug, e.g. change-status
     * @return array<string, mixed>|string|null
     */
    public static function doAction($objectId, $action, ...$params)
    {
        $handlers = ['change-status', 'assign-ticket', 'unassign-ticket', 'auto-route-ticket', 'escalate-on-sla-breach'];

        if (! in_array($action, $handlers, true)) {
            return parent::doAction($objectId, $action, ...$params);
        }

        //  Scoped lookup on purpose: the caller may only act on a ticket they can already
        //  see, exactly as the generated (queued) dispatcher did.
        $ticket = self::visibleOrNotFound($objectId);

        $payload = $params[0] ?? [];

        if (! is_array($payload)) {
            $payload = [];
        }

        return match ($action) {
            'change-status' => TicketWorkflowService::changeStatus($ticket, $payload['status'] ?? null),
            'assign-ticket' => TicketWorkflowService::assign($ticket, $payload['iam_user_id'] ?? null),
            'unassign-ticket' => TicketWorkflowService::unassign($ticket),
            'auto-route-ticket' => TicketWorkflowService::autoRoute($ticket),
            'escalate-on-sla-breach' => TicketWorkflowService::escalateOnSlaBreach($ticket, $payload['type'] ?? null),
        };
    }

    /**
     * The ticket the caller can see, or a 404 like the one a read of it answers with. A write on a
     * ticket outside the caller's scope (a workflow action, a comment) is refused before it starts,
     * instead of answering 200 with an error inside or failing on the missing id with a 500.
     */
    public static function visibleOrNotFound(mixed $uuid): Tickets
    {
        $ticket = is_string($uuid) && Str::isUuid($uuid) ? Tickets::where('uuid', $uuid)->first() : null;

        if (! $ticket) {
            throw new HttpResponseException(response()->json([
                'error' => [
                    'status' => 404,
                    'code' => 'ERROR-NOT-FOUND',
                    'message' => 'Ticket not found.',
                ],
            ], 404));
        }

        return $ticket;
    }

    /**
     * Stamps response/resolution SLA due-dates from the active policy matching the
     * ticket priority. response_time = first-response deadline; sla_resolution_due_at
     * = resolution deadline.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function applySlaDueDates(array $data): array
    {
        $priority = (int) ($data['priority'] ?? 1) ?: 1;

        $policy = SlaPolicies::withoutGlobalScope(AuthorizationScope::class)
            ->where('priority', $priority)
            ->where('is_active', true)
            ->whereNull('iam_account_id')
            //  A policy for an application's own ticket kind is chosen by that application.
            ->when(self::hasKindColumn('support_sla_policies'), fn ($query) => $query->whereNull('kind'))
            ->whereNull('deleted_at')
            ->first();

        if (! $policy) {
            return $data;
        }

        if (! array_key_exists('response_time', $data) || ! $data['response_time']) {
            $data['response_time'] = now()->addMinutes($policy->response_target_minutes);
        }

        if (! array_key_exists('sla_resolution_due_at', $data) || ! $data['sla_resolution_due_at']) {
            $data['sla_resolution_due_at'] = now()->addMinutes($policy->resolution_target_minutes);
        }

        return $data;
    }

    /**
     * The `kind` columns come from a schema script that a database may not have run yet. Without
     * them, a ticket has no kind, so it is written without one instead of failing.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function dropKindWhenUnsupported(array $data): array
    {
        if (array_key_exists('kind', $data) && ! self::hasKindColumn('support_tickets')) {
            unset($data['kind']);
        }

        return $data;
    }

    /**
     * Whether the table has the `kind` column, looked up once per process.
     */
    private static function hasKindColumn(string $table): bool
    {
        static $hasKind = [];

        return $hasKind[$table] ??= Schema::hasColumn($table, 'kind');
    }

    /**
     * Resolves which account the ticket is for. Support staff (admin/specialist) may file on
     * behalf of any account (support_seeker_account_id, uuid → id). Everyone else — and the
     * default — is forced to their own account, so a customer cannot file for someone else
     * even by tampering with the payload.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function resolveSeekerAccount(array $data): array
    {
        $isAgent = UserHelper::hasRole('support-admin') || UserHelper::hasRole('support-specialist');
        $seeker = $data['support_seeker_account_id'] ?? null;

        if ($isAgent && $seeker) {
            if (! is_numeric($seeker)) {
                //  Resolve without the authorization scope: an agent files on behalf of any
                //  account, which is (by design) outside their own account's visibility.
                $seeker = Accounts::withoutGlobalScope(AuthorizationScope::class)
                    ->where('uuid', $seeker)
                    ->value('id');
            }

            if ($seeker) {
                $data['support_seeker_account_id'] = $seeker;

                return $data;
            }
        }

        $data['support_seeker_account_id'] = UserHelper::currentAccount()->id;

        return $data;
    }

    /**
     * Converts a category uuid from the API to the integer FK the column expects.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function normalizeCategory(array $data): array
    {
        if (array_key_exists('common_category_id', $data)
            && $data['common_category_id']
            && ! is_numeric($data['common_category_id'])) {
            $data['common_category_id'] = DatabaseHelper::uuidToId(
                '\NextDeveloper\Commons\Database\Models\Categories',
                $data['common_category_id']
            );
        }

        return $data;
    }
}
