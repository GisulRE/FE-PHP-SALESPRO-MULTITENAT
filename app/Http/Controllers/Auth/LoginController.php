<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Traits\CufdTrait;
use App\Http\Traits\SiatTrait;
use App\Company;
use App\PosSetting;
use App\SiatCufd;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;


class LoginController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Login Controller
    |--------------------------------------------------------------------------
    |
    | This controller handles authenticating users for the application and
    | redirecting them to your home screen. The controller uses a trait
    | to conveniently provide its functionality to your applications.
    |
    */

    use AuthenticatesUsers, SiatTrait, CufdTrait;

    /**
     * Where to redirect users after login.
     *
     * @var string
     */
    protected $redirectTo = '/';

    /**
     * Show the application's login form with optional preloaded company branding by NIT.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\View\View
     */
    public function showLoginForm(Request $request)
    {
        $initialNit = trim((string) (old('nit_login') ?? $request->cookie('remember_nit') ?? session('login_nit') ?? ''));
        $initialCompany = $initialNit !== '' ? $this->resolveCompanyBrandingByNit($initialNit) : null;
        $defaultLogoUrl = file_exists(public_path('logo/logo.png')) ? url('public/logo/logo.png') : null;

        return view('auth.login', [
            'initialNit' => $initialNit,
            'initialCompany' => $initialCompany,
            'defaultLogoUrl' => $defaultLogoUrl,
        ]);
    }

    /**
     * Public JSON endpoint to identify a company and its logo/title by NIT.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function lookupCompanyByNit(Request $request)
    {
        $nit = trim((string) $request->query('nit', $request->input('nit', '')));
        if ($nit === '') {
            return response()->json([
                'found' => false,
                'message' => 'Por favor ingresa un número de NIT.',
            ]);
        }

        $companyData = $this->resolveCompanyBrandingByNit($nit);
        if (!$companyData) {
            return response()->json([
                'found' => false,
                'message' => 'No se encontró ninguna empresa registrada con el NIT ingresado.',
            ]);
        }

        return response()->json([
            'found' => true,
            'company' => $companyData,
        ]);
    }

    /**
     * Resolve company details and general_settings branding for a given NIT.
     *
     * @param  string  $nit
     * @return array|null
     */
    protected function resolveCompanyBrandingByNit($nit)
    {
        $nit = trim((string) $nit);
        if ($nit === '') {
            return null;
        }

        $company = Company::where('nit', $nit)->first();
        if (!$company) {
            return null;
        }

        $setting = null;
        if (Schema::hasTable('general_settings')) {
            $query = DB::table('general_settings');
            if (Schema::hasColumn('general_settings', 'company_id')) {
                $setting = $query->where('company_id', $company->id)->orderByDesc('id')->first();
            } else {
                $setting = $query->orderByDesc('id')->first();
            }
        }

        $siteTitle = ($setting && !empty($setting->site_title)) ? trim((string) $setting->site_title) : $company->name;
        $logoFile = ($setting && !empty($setting->site_logo)) ? trim((string) $setting->site_logo) : null;
        $hasCustomLogo = false;
        $logoUrl = null;

        if ($logoFile !== null && file_exists(public_path('logo/' . $logoFile))) {
            $hasCustomLogo = true;
            $logoUrl = url('public/logo/' . rawurlencode($logoFile));
        }

        return [
            'id' => $company->id,
            'nit' => $company->nit,
            'name' => $company->name,
            'site_title' => $siteTitle,
            'logo_file' => $hasCustomLogo ? $logoFile : null,
            'logo_url' => $logoUrl,
            'has_custom_logo' => $hasCustomLogo,
            'theme' => ($setting && !empty($setting->theme)) ? $setting->theme : 'default.css',
        ];
    }

    public function credentials(Request $request)
    {
        $nitLogin = trim((string) $request->input('nit_login'));
        $userName = trim((string) $request->input('name'));
        Session::put('login_nit', $nitLogin);

        if ($request->has('remember')) {
            \Illuminate\Support\Facades\Cookie::queue('remember_nit', $nitLogin, 525600);
            \Illuminate\Support\Facades\Cookie::queue('remember_username', $userName, 525600);
        } else {
            \Illuminate\Support\Facades\Cookie::queue(\Illuminate\Support\Facades\Cookie::forget('remember_nit'));
            \Illuminate\Support\Facades\Cookie::queue(\Illuminate\Support\Facades\Cookie::forget('remember_username'));
        }

        $companyId = Company::where('nit', $nitLogin)->value('id');
        Session::put('login_company_id', $companyId);

        $this->getToken();

        $suspendedMsg = Session::pull('siat_account_suspended');
        if ($suspendedMsg) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'nit_login' => [$suspendedMsg],
            ]);
        }

        $activeRecaptcha = false;
        if ((env('RECAPTCHAV3_SITEKEY') != null && env('RECAPTCHAV3_SITEKEY') != '') && (env('RECAPTCHAV3_SECRET') != null && env('RECAPTCHAV3_SECRET') != '')) {
            $activeRecaptcha = true;
        } else if (config('recaptchav3')) {
            $recaptcha = config('recaptchav3');
            if ($recaptcha['sitekey'] != '' && $recaptcha['secret'] != '') {
                $activeRecaptcha = true;
            } else {
                $activeRecaptcha = false;
            }
        } else {
            $activeRecaptcha = false;
        }

        if ($activeRecaptcha) {
            $this->validate($request, [
                'g-recaptcha-response' => [
                    'required',
                    'recaptchav3:login,0.5'
                ],
            ]);
        }

        $credentials = $request->only($this->username(), 'password');
        $credentials = array_add($credentials, 'is_deleted', '0');
        $credentials = array_add($credentials, 'company_id', $companyId ?: -1);
        return $credentials;
    }

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('guest')->except(['logout', 'lookupCompanyByNit']);
    }

    public function username()
    {
        return 'name';
    }

    /**
     * After the user is authenticated, flash a flag to open notifications modal.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  mixed $user
     * @return void
     */
    protected function authenticated(Request $request, $user)
    {
        session()->flash('show_notifications_modal', true);
    }
}
