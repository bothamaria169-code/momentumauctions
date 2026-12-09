/*
 * Momentum forms in steps. A form with data-steps and .form-step blocks (each with a
 * data-step-title) is shown one step at a time, with a progress bar on top and Back / Next
 * buttons. It is still one form with one submit: without JavaScript every step simply shows.
 * Next checks the required fields of the step it leaves; after a server error the form opens
 * on the first step that has one.
 */
(function () {
    'use strict';
    function setup(form) {
        var steps = Array.prototype.slice.call(form.querySelectorAll('.form-step'));
        if (steps.length < 2) { return; }
        var bar = document.createElement('ol');
        bar.className = 'form-steps-bar';
        bar.style.setProperty('--steps', steps.length);
        steps.forEach(function (step, i) {
            var li = document.createElement('li');
            li.textContent = step.getAttribute('data-step-title') || 'Step ' + (i + 1);
            li.addEventListener('click', function () { if (i < current || valid(current)) { show(i); } });
            bar.appendChild(li);
        });
        form.insertBefore(bar, steps[0]);

        steps.forEach(function (step, i) {
            var nav = document.createElement('div');
            nav.className = 'form-step-nav';
            if (i > 0) {
                var back = document.createElement('button');
                back.type = 'button'; back.className = 'btn btn-outline'; back.textContent = 'Back';
                back.setAttribute('data-step-back', '');
                back.addEventListener('click', function () { show(i - 1); });
                nav.appendChild(back);
            }
            if (i < steps.length - 1) {
                var next = document.createElement('button');
                next.type = 'button'; next.className = 'btn btn-brand'; next.textContent = 'Next: ' + (steps[i + 1].getAttribute('data-step-title') || 'continue');
                next.setAttribute('data-step-next', '');
                next.addEventListener('click', function () { if (valid(i)) { show(i + 1); } });
                nav.appendChild(next);
            }
            if (nav.children.length) { step.appendChild(nav); }
        });

        var current = 0;
        function valid(i) {
            var fields = steps[i].querySelectorAll('input, select, textarea');
            for (var k = 0; k < fields.length; k++) {
                var f = fields[k];
                if (f.disabled || f.type === 'hidden' || !f.willValidate) { continue; }
                if (!f.checkValidity()) { f.reportValidity(); f.focus(); return false; }
            }
            return true;
        }
        function show(i) {
            current = i;
            steps.forEach(function (step, k) { step.hidden = k !== i; });
            Array.prototype.forEach.call(bar.children, function (li, k) {
                li.classList.toggle('is-current', k === i);
                li.classList.toggle('is-done', k < i);
            });
            var top = bar.getBoundingClientRect().top;
            if (top < 0 || top > window.innerHeight) { bar.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
            var first = steps[i].querySelector('input:not([type=hidden]):not([readonly]), select, textarea');
            if (first && i > 0) { first.focus({ preventScroll: true }); }
        }
        var start = 0;
        steps.some(function (step, k) { if (step.querySelector('.field-error, .error-text')) { start = k; return true; } return false; });
        show(start);
    }
    document.querySelectorAll('form[data-steps]').forEach(setup);
})();
