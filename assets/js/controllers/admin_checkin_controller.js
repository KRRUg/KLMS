import {Controller} from '@hotwired/stimulus';
import $ from 'jquery';

/*
* The following line makes this controller "lazy": it won't be downloaded until needed
* See https://github.com/symfony/stimulus-bridge#lazy-controllers
*/
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['form', 'status']

    async submitForm(event) {
        const $form = $(this.element).find('form');
        const $errors = $(this.element).find('.invalid-feedback');
        const $invalidFields = $(this.element).find('.is-invalid');
        event.preventDefault();

        const checkmark = '<a href="#" class="badge badge-pill ml-3 badge-primary" ' +
            'data-value="true" data-action="hideEmail" data-index="1" data-target="team-section-1" ' +
            'style="pointer-events: none; cursor: default;">' +
            'Erfolgreich! ' +
            '<i class="fas fa-check" style="color: LimeGreen;"></i></a>'

        const showError = (message) => {
            // keep the form and the entered data, so the user can retry
            this.statusTarget.innerHTML = `<span class="text-danger">${message}</span>`;
        };

        let response;
        try {
            // Only an explicit JSON answer counts as success. If the session expired, the request is
            // redirected to the (HTML) login page with status 200, which fails to parse as JSON.
            response = await $.ajax({
                url: $form.prop('action'),
                method: $form.prop('method'),
                data: $form.serialize(),
                dataType: 'json',
            });
        } catch (e) {
            if (e.status === 422 && e.responseText) {
                // validation failed: the response is the re-rendered form with the errors
                this.element.innerHTML = e.responseText;
            } else if (e.status === 200) {
                // not JSON, most likely the login page
                showError('Daten wurden nicht gespeichert. Sitzung abgelaufen? Bitte Seite neu laden und erneut anmelden.');
            } else {
                showError('Fehler beim Speichern, bitte erneut versuchen.');
            }
            return;
        }

        if (response?.confirmed !== true) {
            showError('Daten wurden nicht bestätigt, bitte erneut versuchen.');
            return;
        }
        this.statusTarget.innerHTML = checkmark;
        $errors.remove();
        $invalidFields.removeClass('is-invalid').addClass('is-valid');
        this.dispatch('success', {detail: {html: response.html}});
    }
}