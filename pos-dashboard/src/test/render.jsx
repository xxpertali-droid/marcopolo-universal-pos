import { LocaleProvider } from '../i18n/LocaleContext.jsx'

/**
 * Wrap a component tree in the providers the app's components expect (locale).
 * The currency store is module-level and does not require a provider.
 */
export function withProviders(ui) {
  return <LocaleProvider>{ui}</LocaleProvider>
}
