const UNPROCESSABLE_ENTITY = 422;

/**
 * The popin answers 422 with its form and the field errors; any other failure has no form to show.
 */
export function isReturnedForm(status) {
  return status === UNPROCESSABLE_ENTITY;
}
