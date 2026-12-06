import {Controller} from '@hotwired/stimulus';

/*
* Shows the "confirmed" alert instead of the "not confirmed" one once the
* user data has been confirmed (triggered by the admin-checkin:success event).
*/
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['confirmed', 'unconfirmed']

    confirm() {
        this.confirmedTarget.classList.remove('d-none');
        this.unconfirmedTarget.classList.add('d-none');
    }
}
