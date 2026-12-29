<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\TenantService;
use App\Services\UserService;
use App\Validator\RegisterValidator;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Auth\RegistersUsers;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;

class RegisterController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Register Controller
    |--------------------------------------------------------------------------
    |
    | This controller handles the registration of new users as well as their
    | validation and creation. By default this controller uses a trait to
    | provide this functionality without requiring any additional code.
    |
    */

    use RegistersUsers;

    /**
     * Where to redirect users after registration.
     *
     * @var string
     */
    //    protected $redirectTo = '/email/verify';

    public function __construct(
        protected RegisterValidator $registerValidator,
        protected UserService $userService,
        protected TenantService $tenantService,
    ) {
        $this->middleware('guest');
    }

    public function redirectPath()
    {
        $user = auth()->user();

        $claimedTenantUuid = session('free_audit_conversion.tenant_uuid');
        $claimedLocationId = session('free_audit_conversion.location_id');

        if ($user && is_string($claimedTenantUuid) && is_numeric($claimedLocationId)) {
            return route('filament.dashboard.pages.locations.{location}.profile', [
                'tenant' => $claimedTenantUuid,
                'location' => (int) $claimedLocationId,
            ]);
        }

        if ($user && is_array(session('prospect_conversion')) && filled(session('prospect_conversion.report_uuid'))) {
            return route('prospect-connect.show');
        }

        $intended = Redirect::getIntendedUrl();

        // The registration form remembers the page it was opened from; with none that is the home page.
        if ($intended !== null && rtrim($intended, '/') === rtrim(route('home'), '/')) {
            $intended = null;
        }

        // Preserve invitation_uuid from the intended URL so the user lands on the highlighted invitation
        if ($intended !== null && str_contains($intended, 'invitation')) {
            return $intended;
        }

        if ($user && $this->tenantService->getUserInvitationCount($user) > 0) {
            return route('invitations');
        }

        // A new customer with nowhere particular to go starts in the dashboard, not on the marketing page.
        return $intended ?? url('/dashboard');
    }

    /**
     * Get a validator for an incoming registration request.
     *
     * @return Validator
     */
    protected function validator(array $data)
    {
        return $this->registerValidator->validate($data);
    }

    /**
     * Create a new user instance after a valid registration.
     *
     * @return User
     */
    protected function create(array $data)
    {
        return $this->userService->createUser($data);
    }

    /**
     * Show the application registration form.
     *
     * @return View
     */
    public function showRegistrationForm()
    {
        if (url()->previous() != route('login') && Redirect::getIntendedUrl() === null) {
            Redirect::setIntendedUrl(url()->previous()); // make sure we redirect back to the page we came from
        }

        return view('auth.register', [
            'isOtpLoginEnabled' => config('app.otp_login_enabled'),
        ]);
    }
}
