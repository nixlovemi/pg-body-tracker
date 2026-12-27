@php
    $analyticsStream = in_array($analyticsContext ?? null, ['site', 'app'], true)
        ? config('services.analytics.' . $analyticsContext, [])
        : [];
    $analyticsId = $analyticsStream['measurement_id'] ?? null;
    $analyticsRoute = request()->route();
    $analyticsRouteName = $analyticsRoute ? $analyticsRoute->getName() : null;
    $analyticsPath = $analyticsRoute ? trim($analyticsRoute->uri(), '/') : '';
    // Do not load third-party tracking on signed/parameterized routes or query-bearing requests.
    $analyticsAllowed = app()->environment('production')
        && request()->isMethod('GET')
        && request()->query() === []
        && is_string($analyticsId)
        && preg_match('/\AG-[A-Z0-9]+\z/D', $analyticsId) === 1
        && is_string($analyticsRouteName)
        && in_array($analyticsRouteName, $analyticsStream['routes'] ?? [], true)
        && preg_match('#\A[A-Za-z0-9/_-]*\z#D', $analyticsPath) === 1;
@endphp

@if ($analyticsAllowed)
    @once
        <script>
            (function () {
                function loadAnalytics() {
                    // A URL fragment can also contain sensitive information.
                    if (window.location.search || window.location.hash) return;

                    var measurementId = @json($analyticsId);
                    var pagePath = @json('/' . $analyticsPath);
                    var routeName = @json($analyticsRouteName);
                    // Submit canonical route metadata, never a dynamic document title or full referrer.
                    var referrerOrigin = '';
                    try {
                        if (document.referrer) {
                            var referrer = new URL(document.referrer);
                            if (referrer.protocol === 'https:' || referrer.protocol === 'http:') {
                                referrerOrigin = referrer.origin;
                            }
                        }
                    } catch (error) {
                        // Ignore malformed referrers.
                    }

                    var page = {
                        page_location: window.location.origin + pagePath,
                        page_title: routeName,
                        page_referrer: referrerOrigin
                    };

                    window.dataLayer = window.dataLayer || [];
                    function gtag() { window.dataLayer.push(arguments); }
                    gtag('js', new Date());
                    gtag('config', measurementId, Object.assign({}, page, {
                        send_page_view: false,
                        allow_google_signals: false,
                        allow_ad_personalization_signals: false
                    }));
                    gtag('event', 'page_view', Object.assign({}, page, {send_to: measurementId}));

                    var script = document.createElement('script');
                    script.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(measurementId);
                    script.async = true;
                    script.referrerPolicy = 'no-referrer';
                    document.head.appendChild(script);
                }

                window.addEventListener('DOMContentLoaded', function () {
                    setTimeout(loadAnalytics, 3000);
                }, {once: true});
            })();
        </script>
    @endonce
@endif
