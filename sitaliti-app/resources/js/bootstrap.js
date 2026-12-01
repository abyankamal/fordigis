import axios from 'axios';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

let isRedirectingToLogin = false;

window.axios.interceptors.response.use(
    (response) => response,
    (error) => {
        const status = error?.response?.status;
        const path = window.location.pathname;

        if ((status === 401 || status === 419) && !isRedirectingToLogin && path !== '/login' && !path.startsWith('/verify/')) {
            isRedirectingToLogin = true;
            window.location.assign('/login');
        }

        return Promise.reject(error);
    },
);
