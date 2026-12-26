// Tea-roster step: "I can help on all of them" / "Clear" buttons.
export function initTeaRosterStep(root = document) {
    const form = root.getElementById ? root.getElementById('tea-roster-form') : null;
    if (!form) return;

    form.querySelectorAll('[data-answer-all]').forEach((button) => {
        button.addEventListener('click', () => {
            const value = button.dataset.answerAll;
            form.querySelectorAll('input[type=radio][name^="answers["]').forEach((radio) => {
                radio.checked = value === 'yes' ? radio.value === 'yes' : false;
            });
        });
    });
}
