<?php

namespace App\Http\Controllers\Admin;

use App\Concerns\ExportsFieldGroups;
use App\Exports\AidantAdhesionExportGroups;
use App\Exports\AidantAdhesionFormsExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ExportAidantAdhesionRequest;
use App\Models\AidantAdhesionForm;
use App\Models\Membership;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AidantAdhesionFormController extends Controller
{
    use ExportsFieldGroups;

    public function index(Request $request): Response
    {
        $year = $request->integer('year') ?: null;

        $query = AidantAdhesionForm::query()
            ->where('status', AidantAdhesionForm::STATUS_COMPLETED)
            ->with(['submission.payments' => function ($q) {
                $q->latest();
            }])
            ->when($year, fn ($query, int $year) => $query->anchoringMembershipOf($year))
            ->latest();

        if ($search = $request->string('search')->trim()->value()) {
            $query->where(function ($q) use ($search): void {
                $q->where('email', 'ilike', "%{$search}%")
                    ->orWhere('ref', 'ilike', "%{$search}%")
                    ->orWhere('nom', 'ilike', "%{$search}%")
                    ->orWhere('prenom', 'ilike', "%{$search}%")
                    ->orWhere('phone', 'ilike', "%{$search}%");
            });
        }

        return Inertia::render('admin/adhesion/index', [
            'entries' => $query->paginate(20)->withQueryString()->through(fn (AidantAdhesionForm $form) => [
                'id' => $form->id,
                'ref' => $form->ref,
                'renewal_year' => $form->kind === AidantAdhesionForm::KIND_RENEWAL ? $form->membership_year : null,
                'nom' => $form->nom,
                'prenom' => $form->prenom,
                'email' => $form->email,
                'phone' => $form->phone,
                'departement' => $form->departement,
                'commune' => $form->commune,
                'aidant_type' => $form->aidant_type,
                'created_at' => $form->created_at,
                'payment_status' => $form->submission?->payments->first(fn ($p) => $p->isSuccessful())?->status,
                'payment_amount_cents' => $form->submission?->payments->first(fn ($p) => $p->isSuccessful())?->amount_cents,
            ]),
            'filters' => [
                'search' => $request->string('search')->trim()->value(),
                'year' => $year,
            ],
            'years' => Membership::years(),
            'fieldGroups' => AidantAdhesionExportGroups::metadata(),
        ]);
    }

    public function export(ExportAidantAdhesionRequest $request): BinaryFileResponse
    {
        return $this->downloadFieldGroupExport(
            AidantAdhesionFormsExport::class,
            $request->validated(),
            'adhesions-aidant',
        );
    }

    public function show(AidantAdhesionForm $aidantAdhesionForm): Response
    {
        $aidantAdhesionForm->load(['submission.payments' => function ($q) {
            $q->latest();
        }]);

        $capturedPayment = $aidantAdhesionForm->submission?->payments->first(fn ($p) => $p->isSuccessful());

        return Inertia::render('admin/adhesion/show', [
            'entry' => $aidantAdhesionForm,
            'payment' => $capturedPayment ? [
                'status' => $capturedPayment->status,
                'amount_cents' => $capturedPayment->amount_cents,
                'merchant_reference' => $capturedPayment->merchant_reference,
                'created_at' => $capturedPayment->created_at->toISOString(),
            ] : null,
        ]);
    }
}
