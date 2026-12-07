/*
 * Public survey, one question at a time.
 *
 * The server renders the whole form (it still works without JavaScript);
 * this shows one question per step with Kembali / Lanjut, moves on by itself
 * once a single choice is picked, and shows "Kirim Survei" only on the last
 * question. Steps are the questions conditional-fields.js currently shows,
 * so the service questions follow the chosen "Jenis Pelayanan". Each step is
 * checked by the browser's own rules before moving on; the server validates
 * everything again, and after a failed submit the first question with an
 * error is shown.
 */
const AUTO_NEXT_MS = 300;

export default function initSurveyWizard() {
    const form = document.querySelector('[data-survey-form]');

    if (!form) {
        return;
    }

    const prev = form.querySelector('[data-survey-prev]');
    const next = form.querySelector('[data-survey-next]');
    const submit = form.querySelector('[data-survey-submit]');
    const counter = form.querySelector('[data-survey-counter]');
    const bar = form.querySelector('[data-survey-bar]');
    const questions = [...form.querySelectorAll('[data-field]')];

    let current = questions.find((question) => !question.hidden && question.querySelector('.form-error'))
        ?? questions.find((question) => !question.hidden);
    let timer;

    const steps = () => questions.filter((question) => !question.hidden);

    function render(scroll) {
        const list = steps();
        const index = list.indexOf(current);
        const last = index === list.length - 1;

        questions.forEach((question) => question.classList.toggle('hidden', question !== current));
        form.querySelectorAll('[data-section]').forEach((section) => {
            section.classList.toggle('hidden', !section.contains(current));
        });

        // A class, not the hidden attribute: .btn sets its own display.
        prev.classList.toggle('hidden', index === 0);
        next.classList.toggle('hidden', last);
        submit.classList.toggle('hidden', !last);
        submit.classList.add('flex-1');
        current.classList.add('sm:col-span-2'); // one question per step: full width
        counter.textContent = `Pertanyaan ${index + 1} dari ${list.length}`;
        bar.style.width = `${((index + 1) / list.length) * 100}%`;
        form.querySelector('[data-survey-progress]').hidden = false;

        if (scroll && form.getBoundingClientRect().top < 0) {
            form.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    const firstInvalid = (question) => [...question.querySelectorAll('input, select, textarea')]
        .find((input) => !input.disabled && !input.checkValidity());

    // The browser's own message on the first unanswered or invalid input.
    function valid() {
        return firstInvalid(current)?.reportValidity() ?? true;
    }

    function go(step) {
        clearTimeout(timer);
        const list = steps();
        const target = list[list.indexOf(current) + step];

        if (!target || (step > 0 && !valid())) {
            return;
        }

        current = target;
        render(true);
    }

    prev.addEventListener('click', () => go(-1));
    next.addEventListener('click', () => go(1));

    // A single choice answers the question: move on (after conditional-fields has run).
    form.addEventListener('change', (event) => {
        if (event.target.type === 'radio' && current.contains(event.target) && !next.classList.contains('hidden')) {
            clearTimeout(timer);
            timer = setTimeout(() => go(1), AUTO_NEXT_MS);
        }
    });

    // Enter in a one-line answer goes to the next question, not straight to submit.
    form.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && event.target.tagName === 'INPUT' && !next.classList.contains('hidden')) {
            event.preventDefault();
            go(1);
        }
    });

    // The browser cannot point at an answer on a hidden step: show that step first.
    submit.addEventListener('click', (event) => {
        const question = steps().find((step) => firstInvalid(step));

        if (question && question !== current) {
            event.preventDefault();
            current = question;
            render(true);
            firstInvalid(question).reportValidity();
        }
    });

    render(false);
}
