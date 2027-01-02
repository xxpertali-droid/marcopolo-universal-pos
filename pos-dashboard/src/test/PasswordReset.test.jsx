import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import { ForgotPassword, ResetPassword } from '../components/PasswordReset.jsx'

const post = vi.fn()

vi.mock('../api/client.js', () => ({
  default: { post: (...args) => post(...args) },
  getToken: () => null,
  setToken: vi.fn(),
}))

const wrap = (ui, { entry = '/' } = {}) =>
  render(
    <MemoryRouter initialEntries={[entry]}>
      <LocaleProvider>{ui}</LocaleProvider>
    </MemoryRouter>,
  )

beforeEach(() => {
  post.mockReset()
  localStorage.clear()
})

describe('ForgotPassword', () => {
  it('posts the email and shows the generic confirmation', async () => {
    post.mockResolvedValue({ data: { success: true } })
    wrap(<ForgotPassword />)

    await userEvent.type(screen.getByLabelText('Email'), 'user@example.com')
    await userEvent.click(screen.getByRole('button', { name: 'Send reset link' }))

    expect(post).toHaveBeenCalledWith('/auth/forgot-password', { email: 'user@example.com' })
    expect(await screen.findByText(/a password reset link has been sent/i)).toBeInTheDocument()
    expect(screen.getByText('Back to sign in')).toBeInTheDocument()
  })

  it('shows the validation message and keeps the form on a 422', async () => {
    post.mockRejectedValue({
      response: { status: 422, data: { message: 'Invalid', errors: { email: ['The email field must be a valid email address.'] } } },
    })
    wrap(<ForgotPassword />)

    await userEvent.type(screen.getByLabelText('Email'), 'bad@example.com')
    await userEvent.click(screen.getByRole('button', { name: 'Send reset link' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('The email field must be a valid email address.')
    expect(screen.getByRole('button', { name: 'Send reset link' })).toBeInTheDocument()
  })
})

describe('ResetPassword', () => {
  it('explains the link is incomplete when the token is missing', () => {
    wrap(<ResetPassword />, { entry: '/reset-password' })

    expect(screen.getByText(/missing its token/i)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Reset password' })).not.toBeInTheDocument()
  })

  it('rejects mismatched passwords without calling the API', async () => {
    wrap(<ResetPassword />, { entry: '/reset-password?token=abc&email=user%40example.com' })

    await userEvent.type(screen.getByLabelText('New password'), 'NewPass456')
    await userEvent.type(screen.getByLabelText('Confirm password'), 'OtherPass789')
    await userEvent.click(screen.getByRole('button', { name: 'Reset password' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Passwords do not match.')
    expect(post).not.toHaveBeenCalled()
  })

  it('submits the token, email and new password and shows success', async () => {
    post.mockResolvedValue({ data: { success: true } })
    wrap(<ResetPassword />, { entry: '/reset-password?token=abc&email=user%40example.com' })

    await userEvent.type(screen.getByLabelText('New password'), 'NewPass456')
    await userEvent.type(screen.getByLabelText('Confirm password'), 'NewPass456')
    await userEvent.click(screen.getByRole('button', { name: 'Reset password' }))

    expect(post).toHaveBeenCalledWith('/auth/reset-password', {
      token: 'abc',
      email: 'user@example.com',
      password: 'NewPass456',
      password_confirmation: 'NewPass456',
    })
    expect(await screen.findByText(/Password reset successfully/i)).toBeInTheDocument()
    expect(screen.getByText('Back to sign in')).toBeInTheDocument()
  })

  it('shows the server message for an invalid or expired token', async () => {
    post.mockRejectedValue({
      response: {
        status: 422,
        data: { success: false, message: 'This password reset link is invalid or has expired.', errors: { email: ['This password reset link is invalid or has expired.'] } },
      },
    })
    wrap(<ResetPassword />, { entry: '/reset-password?token=stale&email=user%40example.com' })

    await userEvent.type(screen.getByLabelText('New password'), 'NewPass456')
    await userEvent.type(screen.getByLabelText('Confirm password'), 'NewPass456')
    await userEvent.click(screen.getByRole('button', { name: 'Reset password' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('invalid or has expired')
    expect(screen.getByRole('button', { name: 'Reset password' })).toBeInTheDocument()
  })
})
