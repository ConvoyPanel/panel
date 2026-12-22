/**
 * A sentence for Laravel to translate when the email is sent: `t('Hello :name,', 'name')` builds
 * to `{{ __('Hello :name,', compact('name')) }}`. Each name is a view variable that fills the
 * placeholder of the same name.
 *
 * `compact()` rather than an array, since Vue would escape the `>` of a `=>`.
 */
export const t = (text: string, ...names: string[]) => {
  const quoted = (value: string) => `'${value.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`
  const values = names.length > 0 ? `, compact(${names.map(quoted).join(', ')})` : ''

  return `{{ __(${quoted(text)}${values}) }}`
}
