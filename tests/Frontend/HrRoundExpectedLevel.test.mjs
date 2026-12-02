import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';
import { computed, nextTick, reactive, ref } from 'vue';

// Execute the real editor setup without a browser or network; only Inertia persistence is stubbed.
function editor(rounds = []) {
    const source = readFileSync(new URL('../../resources/js/Pages/HR/HrAssessmentRounds.vue', import.meta.url), 'utf8');
    const { descriptor } = parse(source);
    const script = compileScript(descriptor, { id: 'round-policy-test' }).content
        .replace(/^import .*;\r?\n/gm, '').replace('export default', 'return');
    const useForm = (defaults) => reactive({
        ...defaults, errors: {}, processing: false,
        reset() { Object.assign(this, defaults); },
        clearErrors() { this.errors = {}; },
    });
    const component = new Function('computed', 'nextTick', 'ref', 'router', 'useForm', 'usePoll', script)(computed, nextTick, ref, {}, useForm, () => {});
    return component.setup({ rounds }, { expose() {} });
}

test('new faculty round suggests fixed, standard suggests by_level', () => {
    const view = editor();
    view.form.assessment_method = 'faculty';
    view.suggestExpectationForMethod();
    assert.equal(view.form.expected_level_mode, 'fixed');
    assert.equal(view.form.expected_level_fixed, 4);
    view.form.assessment_method = 'standard';
    view.suggestExpectationForMethod();
    assert.equal(view.form.expected_level_mode, 'by_level');
});

test('HR explicit expectation choice survives later format changes', () => {
    const view = editor();
    view.expectationRuleChosen.value = true;
    view.form.expected_level_mode = 'by_level';
    view.form.assessment_method = 'faculty';
    view.suggestExpectationForMethod();
    assert.equal(view.form.expected_level_mode, 'by_level');
});

test('editing existing round never rewrites its expectation rule', () => {
    const round = { id: 11, name: 'Existing faculty round', assessmentMethod: 'faculty', expectedLevelMode: 'by_level', isActive: false };
    const view = editor([round]);
    view.editRound(round);
    view.suggestExpectationForMethod();
    assert.equal(view.form.expected_level_mode, 'by_level');
    view.editRound({ ...round, assessmentMethod: 'standard', expectedLevelMode: 'fixed', expectedLevelFixed: 5 });
    assert.equal(view.form.expected_level_mode, 'fixed');
    assert.equal(view.form.expected_level_fixed, 5);
});

test('starting another new round clears the previous explicit-choice marker', () => {
    const view = editor();
    view.expectationRuleChosen.value = true;
    view.form.expected_level_mode = 'by_level';
    view.resetForm();
    view.form.assessment_method = 'faculty';
    view.suggestExpectationForMethod();
    assert.equal(view.form.expected_level_mode, 'fixed');
});
