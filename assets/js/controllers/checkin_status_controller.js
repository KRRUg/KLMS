import {Controller} from '@hotwired/stimulus';
import $ from 'jquery';

/*
* Shows the "confirmed" alert instead of the "not confirmed" one once the
* user data has been confirmed (triggered by the admin-checkin:success event),
* collapses the form card and replaces the top cards with the updated HTML from the server.
*/
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['confirmed', 'unconfirmed', 'form', 'topCards']

    confirm(event) {
        const html = event.detail?.html;
        if (this.hasTopCardsTarget && typeof html === 'string' && html.trim() !== '') {
            this.topCardsTarget.innerHTML = html;
        }
        this.confirmedTarget.classList.remove('d-none');
        this.unconfirmedTarget.classList.add('d-none');
        // Bootstrap collapse also updates the toggle button (.collapsed, aria-expanded)
        $(this.formTarget).collapse('hide');
    }
}
