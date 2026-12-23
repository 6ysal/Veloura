$ErrorActionPreference = 'Stop'
$base = [Uri]'http://127.0.0.1:8001/'
$helper = Join-Path $PSScriptRoot 'phase4_http_rate_helper.php'
$customerEmail = $env:VELOURA_PHASE4_HTTP_CUSTOMER_EMAIL
$customerPassword = $env:VELOURA_PHASE4_HTTP_CUSTOMER_PASSWORD
$wrongPassword = $env:VELOURA_PHASE4_HTTP_WRONG_PASSWORD
$registrationPassword = $env:VELOURA_PHASE4_HTTP_TEST_PASSWORD
if ([string]::IsNullOrWhiteSpace($customerEmail) -or [string]::IsNullOrWhiteSpace($customerPassword) -or [string]::IsNullOrWhiteSpace($wrongPassword) -or [string]::IsNullOrWhiteSpace($registrationPassword)) { throw 'Synthetic HTTP test values must be supplied through process-scoped environment variables.' }
$unknownEmail = 'phase4-http-' + [Guid]::NewGuid().ToString('N') + '@example.test'
$otherEmail = 'phase4-http-' + [Guid]::NewGuid().ToString('N') + '@example.test'
$loopback = '127.0.0.1'
$script:phase4CheckCount = 0
$ratePairs = @(
    'login_account', $customerEmail,
    'login_account', $unknownEmail,
    'login_account', $otherEmail,
    'login_ip', $loopback,
    'register_email', $customerEmail,
    'register_ip', $loopback,
    'resend_email', $customerEmail,
    'resend_ip', $loopback
)

function Assert-Pass([bool]$condition, [string]$label) {
    if (!$condition) { throw "FAIL $label" }
    $script:phase4CheckCount++
    Write-Output "PASS $label"
}
function New-Context {
    $handler = [System.Net.Http.HttpClientHandler]::new()
    $handler.AllowAutoRedirect = $false
    $handler.CookieContainer = [System.Net.CookieContainer]::new()
    return [pscustomobject]@{ Handler=$handler; Client=[System.Net.Http.HttpClient]::new($handler) }
}
function Get-Page($context, [string]$path) {
    $response = $context.Client.GetAsync([Uri]::new($base, $path)).GetAwaiter().GetResult()
    return [pscustomobject]@{ Response=$response; Body=$response.Content.ReadAsStringAsync().GetAwaiter().GetResult() }
}
function Get-Csrf([string]$html) {
    $match = [regex]::Match($html, 'name="csrf_token"\s+value="([^"]+)"')
    if (!$match.Success) { throw 'CSRF input was not found.' }
    return $match.Groups[1].Value
}
function Post-Form($context, [string]$path, [hashtable]$values) {
    $pairs = [System.Collections.Generic.List[System.Collections.Generic.KeyValuePair[string,string]]]::new()
    foreach ($key in $values.Keys) { $pairs.Add([System.Collections.Generic.KeyValuePair[string,string]]::new($key, [string]$values[$key])) }
    $content = [System.Net.Http.FormUrlEncodedContent]::new($pairs)
    return $context.Client.PostAsync([Uri]::new($base, $path), $content).GetAwaiter().GetResult()
}
function Invoke-RateHelper([string]$action, [string[]]$pairs) {
    & php $helper $action @pairs | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "Isolated rate helper failed during $action." }
    if ($action -eq 'check') { $script:phase4CheckCount += [int]($pairs.Count / 3) }
}
function Get-LocationValue($response) {
    foreach ($entry in $response.Headers) { if ($entry.Key -ieq 'Location') { return [string](@($entry.Value) -join '') } }
    return ''
}

$context = New-Context
$publicContext = $null
try {
    Invoke-RateHelper 'cleanup' $ratePairs
    $guest = Get-Page $context 'public/profile.php'
    Assert-Pass ([int]$guest.Response.StatusCode -eq 302 -and $guest.Response.Headers.Contains('Content-Security-Policy')) 'Guest redirect carries CSP'
    $guest.Response.Dispose()
    $login = Get-Page $context 'app/auth/login.php'
    $cookieNames = @($context.Handler.CookieContainer.GetCookies($base) | ForEach-Object { $_.Name })
    Assert-Pass ([int]$login.Response.StatusCode -eq 200 -and $cookieNames -contains 'VELOURA_PHASE3_DEMO') 'Login page uses the isolated cookie and returns HTTP 200'
    Assert-Pass ($login.Response.Headers.Contains('X-Content-Type-Options') -and $login.Response.Headers.Contains('X-Frame-Options') -and $login.Response.Headers.Contains('Referrer-Policy') -and $login.Response.Headers.Contains('Content-Security-Policy')) 'Login page includes expected security headers'
    $csp = @($login.Response.Headers.GetValues('Content-Security-Policy')) -join ' '
    Assert-Pass ($csp.Contains("script-src 'self'") -and !$csp.Contains('unsafe-inline') -and $csp.Contains('style-src ''self'' https://fonts.googleapis.com') -and $csp.Contains('font-src ''self'' https://fonts.gstatic.com') -and $csp.Contains('images.unsplash.com')) 'CSP allows required local and branded assets without inline execution or styling'
    Assert-Pass (!$login.Response.Headers.Contains('Strict-Transport-Security')) 'Local HTTP demo does not emit HTTPS-only HSTS'
    $csrf = Get-Csrf $login.Body
    $login.Response.Dispose()

    foreach ($path in @('public/index.php', 'public/products.php', 'public/product-details.php?id=1', 'public/cart.php', 'public/checkout.php', 'public/offers.php')) {
        $page = Get-Page $context $path
        $body = $page.Body
        $noInlineStyle = ![regex]::IsMatch($body, '(?i)\sstyle\s*=|<style\b')
        $noInlineScript = ![regex]::IsMatch($body, '(?is)<script(?![^>]*\bsrc\s*=)[^>]*>|\son[a-z]+\s*=')
        $status = [int]$page.Response.StatusCode
        $expectedPageStatus = $status -eq 200 -or (($path -eq 'public/cart.php' -or $path -eq 'public/checkout.php') -and $status -eq 302)
        Assert-Pass ($expectedPageStatus -and $page.Response.Headers.Contains('Content-Security-Policy')) "$path returns an expected page status with CSP"
        Assert-Pass ($noInlineStyle -and $noInlineScript) "$path contains no inline style or script attributes"
        $page.Response.Dispose()
    }
    $pagesCss = Get-Page $context 'public/assets/css/pages.css'
    Assert-Pass ([int]$pagesCss.Response.StatusCode -eq 200) 'Extracted page stylesheet is served from the local asset path'
    $pagesCss.Response.Dispose()

    1..5 | ForEach-Object {
        $response = Post-Form $context 'app/auth/login.php' @{email=$unknownEmail;password=$wrongPassword;csrf_token=$csrf}
        Assert-Pass ([int]$response.StatusCode -eq 200 -and !$response.Content.ReadAsStringAsync().GetAwaiter().GetResult().Contains('temporarily')) "Invalid login attempt $_ is processed before lockout"
        $response.Dispose()
    }
    $locked = Post-Form $context 'app/auth/login.php' @{email=$unknownEmail;password=$wrongPassword;csrf_token=$csrf}
    Assert-Pass ([int]$locked.StatusCode -eq 200 -and $locked.Content.ReadAsStringAsync().GetAwaiter().GetResult().Contains('Please try again later.')) 'Account is temporarily restricted after five failed logins'
    $locked.Dispose()
    Invoke-RateHelper 'check' @('login_account', $unknownEmail, '5', 'login_ip', $loopback, '5')

    Invoke-RateHelper 'expire' @('login_account', $unknownEmail)
    $expiredLockout = Post-Form $context 'app/auth/login.php' @{email=$unknownEmail;password=$wrongPassword;csrf_token=$csrf}
    Assert-Pass ([int]$expiredLockout.StatusCode -eq 200 -and !$expiredLockout.Content.ReadAsStringAsync().GetAwaiter().GetResult().Contains('Please try again later.')) 'Expired login restriction allows a fresh attempt'
    $expiredLockout.Dispose()

    $otherFailure = Post-Form $context 'app/auth/login.php' @{email=$otherEmail;password=$wrongPassword;csrf_token=$csrf}
    Assert-Pass ([int]$otherFailure.StatusCode -eq 200 -and !$otherFailure.Content.ReadAsStringAsync().GetAwaiter().GetResult().Contains('Please try again later.')) 'A separate account remains independent of another account lockout'
    $otherFailure.Dispose()

    Invoke-RateHelper 'seed' @('login_account', $customerEmail, '2')
    $successfulLogin = Post-Form $context 'app/auth/login.php' @{email=$customerEmail;password=$customerPassword;csrf_token=$csrf}
    Assert-Pass ([int]$successfulLogin.StatusCode -eq 302 -and (Get-LocationValue $successfulLogin) -like '*index.php') 'Synthetic customer authentication succeeds'
    Assert-Pass ($successfulLogin.Headers.Contains('Content-Security-Policy')) 'Authentication redirect carries CSP'
    $successfulLogin.Dispose()
    Invoke-RateHelper 'check' @('login_account', $customerEmail, '0')
    $adminPage = Get-Page $context 'public/admin.php'
    Assert-Pass ([int]$adminPage.Response.StatusCode -eq 403 -and $adminPage.Response.Headers.Contains('Content-Security-Policy')) 'Customer authorization denial is HTTP 403 with CSP'
    $adminPage.Response.Dispose()
    $profile = Get-Page $context 'public/profile.php'
    $logoutCsrf = Get-Csrf $profile.Body
    $profile.Response.Dispose()
    $logout = Post-Form $context 'app/auth/logout.php' @{csrf_token=$logoutCsrf}
    Assert-Pass ([int]$logout.StatusCode -eq 302 -and $logout.Headers.Contains('Content-Security-Policy')) 'Ordinary logout redirects with CSP'
    $logout.Dispose()

    $publicContext = New-Context
    $registerPage = Get-Page $publicContext 'app/auth/register.php'
    $registerCsrf = Get-Csrf $registerPage.Body
    $registerPage.Response.Dispose()
    1..4 | ForEach-Object {
        $response = Post-Form $publicContext 'app/auth/register.php' @{name='Synthetic Test';email=$customerEmail;password=$registrationPassword;confirm_password=$registrationPassword;csrf_token=$registerCsrf}
        Assert-Pass ([int]$response.StatusCode -eq 200) "Registration rate-limit request $_ returns safely"
        $response.Dispose()
    }
    Invoke-RateHelper 'check' @('register_email', $customerEmail, '4', 'register_ip', $loopback, '4')

    $resendPage = Get-Page $publicContext 'app/auth/resend-verification.php'
    $resendCsrf = Get-Csrf $resendPage.Body
    $resendPage.Response.Dispose()
    1..4 | ForEach-Object {
        $response = Post-Form $publicContext 'app/auth/resend-verification.php' @{email=$customerEmail;csrf_token=$resendCsrf}
        Assert-Pass ([int]$response.StatusCode -eq 200) "Resend rate-limit request $_ returns safely"
        $response.Dispose()
    }
    Invoke-RateHelper 'check' @('resend_email', $customerEmail, '4', 'resend_ip', $loopback, '4')

    $blocked = Get-Page $publicContext 'config/database.php'
    Assert-Pass ([int]$blocked.Response.StatusCode -eq 404 -and $blocked.Response.Headers.Contains('Content-Security-Policy')) 'Private configuration is blocked with security headers'
    $blocked.Response.Dispose()
    Write-Output "RESULT $script:phase4CheckCount/$script:phase4CheckCount"
} finally {
    Invoke-RateHelper 'cleanup' $ratePairs
    if ($publicContext) {
        $publicContext.Client.Dispose()
        $publicContext.Handler.Dispose()
    }
    $context.Client.Dispose()
    $context.Handler.Dispose()
}
