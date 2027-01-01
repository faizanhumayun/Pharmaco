{{--
    An expiry further off than medicine is ever made to last is nearly always a
    slip of the keys: 2052 for 2025. It is asked about, never refused.
--}}
@once
    <script>
        /** "Nov 2052" where a month ("2052-11") is more than ten years away, else nothing. */
        window.farExpiry = function (month) {
            const m = String(month || '').match(/^(\d{4})-(\d{2})/);
            const now = new Date();
            if (! m || (Number(m[1]) - now.getFullYear()) * 12 + Number(m[2]) - (now.getMonth() + 1) <= 120) return '';

            return ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'][Number(m[2]) - 1] + ' ' + m[1];
        };
    </script>
@endonce
