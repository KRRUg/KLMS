import {Controller} from '@hotwired/stimulus';
import $ from 'jquery';

/*
* The following line makes this controller "lazy": it won't be downloaded until needed
* See https://github.com/symfony/stimulus-bridge#lazy-controllers
*/
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = []

    // Add the controller to the Container around the DataTable to autofocus the search input once.
    connect() {
        // As the controller is lazy, the DataTable may already be initialized (admin.js builds it on DOM ready).
        if (this.focusSearch()) {
            return;
        }
        this.onInit = () => this.focusSearch();
        $(this.element).find('table').one('init.dt', this.onInit);
    }

    disconnect() {
        if (this.onInit) {
            $(this.element).find('table').off('init.dt', this.onInit);
        }
    }

    focusSearch() {
        const $search = $(this.element).find('div.dataTables_filter input[type=search]');
        if ($search.length === 0) {
            return false;
        }
        $search.trigger('focus');
        return true;
    }
}
