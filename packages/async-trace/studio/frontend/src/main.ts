import '@fontsource-variable/inter';
import '@fontsource-variable/jetbrains-mono';
import '../style.css';
import { mount } from 'svelte';
import App from './App.svelte';

const target = document.getElementById('studio')!;
try {
  mount(App, { target });
} catch (error) {
  target.setAttribute('role', 'alert');
  target.textContent = error instanceof Error ? error.message : String(error);
}
