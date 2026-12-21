<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Action;
use App\Models\ActionCategory;
use App\Models\AidantAdhesionForm;
use App\Models\ContactForm;
use App\Models\Coupon;
use App\Models\Membership;
use App\Models\MoiAussiForm;
use App\Models\PartenaireForm;
use App\Models\PressArticle;
use App\Models\SoutienForm;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('admin/dashboard', [
            'stats' => [
                'moi_aussi' => MoiAussiForm::count(),
                'soutien' => SoutienForm::whereHas('submission.payments', function ($q): void {
                    $q->whereIn('status', ['captured', 'authorized']);
                })->count(),
                'partenaire' => PartenaireForm::whereHas('submission.payments', function ($q): void {
                    $q->whereIn('status', ['captured', 'authorized']);
                })->count(),
                'contact' => ContactForm::count(),
                'adhesion' => AidantAdhesionForm::where('status', AidantAdhesionForm::STATUS_COMPLETED)->count(),
                'coupons' => Coupon::count(),
                'actions' => Action::count(),
                'action_categories' => ActionCategory::count(),
                'press_articles' => PressArticle::count(),
            ],
            'membershipYears' => Membership::statsByYear(),
        ]);
    }
}
