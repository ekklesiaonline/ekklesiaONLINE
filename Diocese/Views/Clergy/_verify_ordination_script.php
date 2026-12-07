<script {csp-script-nonce}>
(function () {
    if (window.ekklesiaInitOrdinationVerificationForm) {
        return;
    }

    window.ekklesiaInitOrdinationVerificationForm = function (form) {
        if (!form) {
            return function () {};
        }

        const submit = form.querySelector('button[type="submit"], input[type="submit"]');
        const trackWrap = form.querySelector('[data-ordination-deacon-track-wrap]');
        const track = form.querySelector('select[name="deacon_track"]');
        const ordainedOn = form.querySelector('input[name="ordained_on"]');
        const evidence = form.querySelector('input[name="evidence_reference"]');

        function selectedOrder() {
            const checked = form.querySelector('input[name="order_code"]:checked');
            return checked ? checked.value : '';
        }

        function sync() {
            const order = selectedOrder();
            const needsTrack = order === 'deacon';

            if (trackWrap) {
                trackWrap.classList.toggle('d-none', !needsTrack);
            }
            if (track) {
                track.disabled = !needsTrack;
                track.required = needsTrack;
                if (!needsTrack) {
                    track.value = '';
                }
            }

            const complete = order !== ''
                && ordainedOn !== null && ordainedOn.value !== ''
                && evidence !== null && evidence.value.trim() !== ''
                && (!needsTrack || (track !== null && track.value !== ''));

            if (submit) {
                submit.disabled = !complete;
            }
        }

        form.addEventListener('input', sync);
        form.addEventListener('change', sync);
        form.ekklesiaSyncOrdinationVerification = sync;
        sync();

        return sync;
    };
})();
</script>
