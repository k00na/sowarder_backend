@if (config('sowarder.demo_quick_login_enabled'))
    <button
        type="button"
        id="sowarder-demo-quick-login"
        wire:click="demoQuickLogin"
        hidden
    ></button>
    <script>
        (() => {
            const needed = 5;
            const windowMs = 8000;
            let count = 0;
            let timer = null;
            const selector = '.fi-logo, .fi-brand, .fi-simple-header-heading, .fi-simple-header-subheading';

            document.addEventListener('click', (event) => {
                if (!(event.target instanceof Element) || event.target.closest(selector) === null) {
                    return;
                }

                count += 1;
                window.clearTimeout(timer);
                timer = window.setTimeout(() => {
                    count = 0;
                }, windowMs);

                if (count < needed) {
                    return;
                }

                count = 0;
                document.getElementById('sowarder-demo-quick-login')?.click();
            });
        })();
    </script>
@endif
