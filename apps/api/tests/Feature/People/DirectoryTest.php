<?php

namespace Tests\Feature\People;

use App\Models\AuditEvent;
use App\Models\CapabilityGrant;
use App\Models\EmployeePrivateProfile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Directory and private HR profile (specification sections 3, 15; AC01 for people data). */
class DirectoryTest extends TestCase
{
    public function test_directory_is_scoped_to_self_team_or_organization(): void
    {
        $self = $this->as('ali')->getApi('/employees')->assertOk();
        $this->assertSame([$this->emp('ali')], collect($self->json('items'))->pluck('id')->all());

        $team = collect($this->as('hamza')->getApi('/employees')->assertOk()->json('items'))->pluck('displayName');
        $this->assertContains('Ali Hassan', $team);
        $this->assertContains('Usman Tariq', $team);
        $this->assertContains('Hamza Qureshi', $team);
        $this->assertNotContains('Sana Malik', $team);
        $this->assertNotContains('Ayesha Raza', $team);

        $all = $this->as('ayesha')->getApi('/employees')->assertOk();
        $this->assertCount(12, $all->json('items'));
        $names = collect($all->json('items'))->pluck('displayName')->all();
        $sorted = $names;
        usort($sorted, 'strcasecmp');
        $this->assertSame($sorted, $names);
    }

    public function test_directory_rows_carry_team_manager_roles_and_work_contact_only(): void
    {
        $rows = collect($this->as('sana')->getApi('/employees')->assertOk()->json('items'))->keyBy('displayName');
        $hamza = $rows['Hamza Qureshi'];
        $this->assertSame('LP-005', $hamza['employeeCode']);
        $this->assertSame('Design', $hamza['teamName']);
        $this->assertSame('Ayesha Raza', $hamza['managerName']);
        $this->assertSame(['MANAGER', 'EMPLOYEE'], $hamza['roles']);
        $this->assertSame('ACTIVE', $hamza['employmentStatus']);
        $this->assertSame('hamza@legacypixels.test', $hamza['workEmail']);
        $this->assertArrayHasKey('workPhone', $hamza);
        $this->assertSame([], $rows['Maryam Siddiqui']['roles']);
        foreach (['legalName', 'paymentReference', 'paymentReferenceMasked', 'emergencyContactName', 'baseRate', 'compensation'] as $private) {
            $this->assertArrayNotHasKey($private, $hamza);
        }
    }

    public function test_directory_filters_by_team_status_and_search(): void
    {
        $this->as('ayesha');
        $video = collect($this->getApi('/employees?team='.$this->id('team-video'))->json('items'))->pluck('displayName')->all();
        $this->assertSame(['Hira Aslam', 'Usman Tariq'], $video);
        $this->assertSame(['Kamran Shah'], collect($this->getApi('/employees?status=SUSPENDED')->json('items'))->pluck('displayName')->all());
        $this->assertSame(['Maryam Siddiqui'], collect($this->getApi('/employees?status=INVITED')->json('items'))->pluck('displayName')->all());
        $this->assertSame(['Zara Khan'], collect($this->getApi('/employees?q=design%20lead')->json('items'))->pluck('displayName')->all());
        $this->assertSame(['Bilal Ahmed'], collect($this->getApi('/employees?q=lp-002')->json('items'))->pluck('displayName')->all());
        // A filter never widens the scope.
        $this->assertSame([], $this->as('ali')->getApi('/employees?team='.$this->id('team-video'))->json('items'));
    }

    public function test_directory_supports_cursor_paging(): void
    {
        $this->as('ayesha');
        $first = $this->getApi('/employees?limit=5')->assertOk();
        $this->assertCount(5, $first->json('items'));
        $this->assertNotNull($first->json('nextCursor'));
        $second = $this->getApi('/employees?limit=5&cursor='.urlencode($first->json('nextCursor')))->assertOk();
        $this->assertCount(5, $second->json('items'));
        $this->assertSame([], array_intersect(collect($first->json('items'))->pluck('id')->all(), collect($second->json('items'))->pluck('id')->all()));
    }

    public function test_auditor_reads_the_directory_but_users_without_the_permission_do_not(): void
    {
        $this->assertCount(12, $this->as('nadia')->getApi('/employees')->assertOk()->json('items'));
        DB::table('role_assignments')->where('user_id', $this->usr('ali'))->update(['valid_to' => now()->subDays(2)->toDateString()]);
        $this->assertApiError($this->as('ali')->getApi('/employees'), 403, 'FORBIDDEN');
    }

    public function test_profile_detail_flags_reflect_the_viewer(): void
    {
        $ali = $this->emp('ali');
        $this->as('ali')->getApi("/employees/$ali")->assertOk()
            ->assertJsonPath('isSelf', true)->assertJsonPath('canEditContact', true)
            ->assertJsonPath('canManage', false)->assertJsonPath('canReadPrivate', true)
            ->assertJsonPath('startDate', '2023-07-03')->assertJsonPath('teamName', 'Design');

        $this->as('hamza')->getApi("/employees/$ali")->assertOk()
            ->assertJsonPath('isSelf', false)->assertJsonPath('canEditContact', false)
            ->assertJsonPath('canManage', false)->assertJsonPath('canReadPrivate', false)
            ->assertJsonMissingPath('startDate')->assertJsonMissingPath('endDate'); // employment dates are private HR data

        $this->as('sana')->getApi("/employees/$ali")->assertOk()
            ->assertJsonPath('canEditContact', true)->assertJsonPath('canManage', true)->assertJsonPath('canReadPrivate', true)
            ->assertJsonPath('startDate', '2023-07-03');

        $this->as('bilal')->getApi("/employees/$ali")->assertOk()
            ->assertJsonPath('canManage', true)->assertJsonPath('canReadPrivate', false)->assertJsonPath('canEditContact', false);
    }

    public function test_ac01_employee_cannot_open_a_colleague_by_changing_the_id(): void
    {
        $fatima = $this->emp('fatima');
        $this->assertApiError($this->as('ali')->getApi("/employees/$fatima"), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi("/employees/$fatima/private"), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi("/employees/$fatima/offboarding"), 403, 'FORBIDDEN');
        $this->assertApiError($this->getApi('/employees/'.$this->id('no-such-employee')), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi('/employees/not-a-uuid'), 404, 'NOT_FOUND');

        // The attempt on the colleague's private record is on the audit trail.
        $this->assertTrue(AuditEvent::query()->where('action', 'employee.private.read')->where('target_id', $fatima)
            ->where('actor_id', $this->usr('ali'))->where('result', 'DENIED')->exists());
    }

    public function test_employee_reads_own_private_profile_with_a_masked_payment_reference(): void
    {
        $ali = $this->emp('ali');
        $raw = EmployeePrivateProfile::query()->withoutGlobalScopes()->find($ali)->payment_reference;
        $response = $this->as('ali')->getApi("/employees/$ali/private")->assertOk();
        $response->assertJsonPath('employeeId', $ali)->assertJsonPath('legalName', 'Ali Hassan')
            ->assertJsonStructure(['emergencyContactName', 'emergencyContactPhone', 'paymentReferenceMasked', 'documents' => [['id', 'name', 'category', 'uploadedAt']], 'acknowledgements' => [['policyType', 'version', 'acknowledgedAt']]])
            ->assertJsonMissingPath('paymentReference')->assertJsonMissingPath('baseRate');
        $this->assertStringNotContainsString($raw, $response->getContent());
        $this->assertStringEndsWith(substr($raw, -4), $response->json('paymentReferenceMasked'));
        $this->assertSame(['Employment agreement.pdf', 'Monitoring notice acknowledgement.pdf'], collect($response->json('documents'))->pluck('name')->all());
        $this->assertSame(['MONITORING', 'ATTENDANCE'], collect($response->json('acknowledgements'))->pluck('policyType')->all());
        $this->assertArrayNotHasKey('mediaId', $response->json('documents.0'));

        // Reading your own record is not a sensitive read by "someone else".
        $this->assertFalse(AuditEvent::query()->where('action', 'employee.private.read')->where('actor_id', $this->usr('ali'))->exists());
    }

    public function test_hr_read_of_a_private_profile_is_audited_with_the_reason(): void
    {
        $ali = $this->emp('ali');
        $this->as('sana')->getApi("/employees/$ali/private?reason=Contract%20renewal")->assertOk()->assertJsonPath('legalName', 'Ali Hassan');
        $event = AuditEvent::query()->where('action', 'employee.private.read')->where('target_id', $ali)->where('actor_id', $this->usr('sana'))->first();
        $this->assertNotNull($event);
        $this->assertSame('SUCCESS', $event->result);
        $this->assertSame('Contract renewal', $event->reason);

        $this->as('ayesha')->getApi("/employees/$ali/private")->assertOk();
        $this->assertTrue(AuditEvent::query()->where('action', 'employee.private.read')->where('actor_id', $this->usr('ayesha'))->where('result', 'SUCCESS')->exists());
    }

    public function test_ac01_manager_payroll_and_auditor_cannot_read_private_hr_data(): void
    {
        $ali = $this->emp('ali');
        foreach (['hamza', 'omar', 'nadia'] as $persona) {
            $response = $this->as($persona)->getApi("/employees/$ali/private");
            $this->assertApiError($response, 403, 'FORBIDDEN');
            $this->assertStringNotContainsString('Ali Hassan', $response->getContent());
            $this->assertTrue(AuditEvent::query()->where('action', 'employee.private.read')->where('target_id', $ali)
                ->where('actor_id', $this->usr($persona))->where('result', 'DENIED')->exists(), "$persona denial is audited");
        }
    }

    public function test_ac01_administrator_needs_an_explicit_grant_and_loses_access_when_it_is_revoked(): void
    {
        $ali = $this->emp('ali');
        $this->assertApiError($this->as('bilal')->getApi("/employees/$ali/private"), 403, 'FORBIDDEN');
        $this->assertTrue(AuditEvent::query()->where('action', 'employee.private.read')->where('actor_id', $this->usr('bilal'))->where('result', 'DENIED')->exists());

        $grant = $this->as('ayesha')->postApi('/capability-grants', [
            'userId' => $this->usr('bilal'), 'permission' => 'employee.private.read:organization',
            'validFrom' => now()->toDateString(), 'reason' => 'HR cover while Sana is on leave',
        ])->assertOk()->assertJsonPath('status', 'ACTIVE');

        $this->as('bilal')->getApi("/employees/$ali/private")->assertOk()->assertJsonPath('legalName', 'Ali Hassan');
        $this->getApi("/employees/$ali")->assertOk()->assertJsonPath('canReadPrivate', true);
        $this->assertTrue(AuditEvent::query()->where('action', 'employee.private.read')->where('actor_id', $this->usr('bilal'))->where('result', 'SUCCESS')->exists());

        $this->as('ayesha')->postApi('/capability-grants/'.$grant->json('id').'/revoke', ['reason' => 'Cover ended'])->assertOk()->assertJsonPath('status', 'REVOKED');
        $this->assertNotNull(CapabilityGrant::query()->withoutGlobalScopes()->find($grant->json('id'))->revoked_at);
        $this->assertApiError($this->as('bilal')->getApi("/employees/$ali/private"), 403, 'FORBIDDEN');
    }
}
