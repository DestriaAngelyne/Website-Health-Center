import axios from 'axios'

const api = axios.create({
  baseURL: window.location.origin + '/api',
  headers: {
    'Content-Type': 'application/json',
    'Accept': 'application/json',
    'X-Requested-With': 'XMLHttpRequest'
  },
  withCredentials: true
})

api.interceptors.request.use((config) => {
  const token = localStorage.getItem('auth_token')
  if (token) {
    config.headers.Authorization = `Bearer ${token}`
  }
  return config
})

api.interceptors.response.use(
  (response) => response,
  (error) => {
    // Lapisan kedua: pengaman utamanya ada di backend (CheckRole).
    if (
      error.response?.status === 403 &&
      error.response?.data?.code === 'PASSWORD_CHANGE_REQUIRED' &&
      window.location.pathname !== '/pasien/ganti-password'
    ) {
      window.location.assign('/pasien/ganti-password')
    }
    return Promise.reject(error)
  }
)

export default api
