import '@fontsource-variable/inter';
import '@fontsource-variable/jetbrains-mono';
import '../style.css';
import { mount } from 'svelte';
import App from './App.svelte';

mount(App, { target: document.getElementById('studio')! });
