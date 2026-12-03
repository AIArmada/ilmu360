<?php

declare(strict_types=1);

namespace App\Features\Membership\EntryPoints\Livewire\Pages\MembershipApplications;

use App\Features\Membership\Api\MembershipApplicationDetail;
use App\Features\Membership\Api\MembershipApplications;
use App\Platform\Ui\InteractsWithToasts;
use App\Shared\Auth\AccountActor;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\Paginator;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use RuntimeException;

#[Layout('layouts.app')]
#[Title('My Membership Claims')]
class Index extends Component
{
    use InteractsWithToasts;
    use WithPagination;

    public function mount(): void
    {
        $this->accountId();
    }

    /**
     * @return Paginator<int, MembershipApplicationDetail>
     */
    #[Computed]
    public function myApplications(): Paginator
    {
        $page = Paginator::resolveCurrentPage('claims_page');
        $result = app(MembershipApplications::class)->forApplicantPage($this->accountId(), $page, 20);

        return (new Paginator($result['items'], 20, $page, ['pageName' => 'claims_page', 'path' => Paginator::resolveCurrentPath()]))->hasMorePagesWhen($result['has_more']);
    }

    public function cancel(string $applicationId, MembershipApplications $membershipApplications): void
    {
        try {
            $detail = $membershipApplications->cancelForApplicant($this->accountId(), $applicationId);
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() !== 'Only pending membership applications can be cancelled.') {
                throw $exception;
            }

            $this->errorToast(__('Only pending claims can be cancelled.'));

            return;
        }

        abort_if(! $detail instanceof MembershipApplicationDetail, 404);

        unset($this->myApplications);
        $this->successToast(__('Membership claim cancelled.'));
    }

    public function render(): View
    {
        return view('membership::livewire.pages.membership-applications.index');
    }

    private function accountId(): string
    {
        $account = auth()->user();
        abort_unless($account instanceof AccountActor, 403);

        return $account->actorId();
    }
}
