/**
 * @file
 * Small behaviours for the Decionis Commerce admin pages.
 */
((Drupal, once) => {
  /**
   * Moves focus to the part of the page a submitted step opened.
   *
   * A review step or a result replaces the form on reload; focus goes to its
   * heading so keyboard and screen reader users start where the page changed.
   */
  Drupal.behaviors.decionisFocus = {
    attach(context) {
      once('decionis-focus', '[data-decionis-focus]', context).slice(0, 1).forEach((element) => {
        element.focus();
      });
    },
  };

  /**
   * Prints the report the button belongs to.
   */
  Drupal.behaviors.decionisPrint = {
    attach(context) {
      once('decionis-print', '[data-decionis-print]', context).forEach((button) => {
        button.hidden = false;
        button.addEventListener('click', (event) => {
          event.preventDefault();
          window.print();
        });
      });
    },
  };
})(Drupal, once);
