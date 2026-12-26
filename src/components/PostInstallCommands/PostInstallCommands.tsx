import { FC } from 'react';
import { COMMAND_TEMPLATES, defaultParams, parseTemplate, renderTemplate } from '../../helpers/commandTemplates';
import './PostInstallCommands.css';

interface Props {
  value: string;
  onChange: (script: string) => void;
}

/** Template picker plus the script itself; a script changed by hand counts as custom. */
export const PostInstallCommands: FC<Props> = ({ value, onChange }) => {
  const current = parseTemplate(value);

  const select = (id: string) => {
    if (!current && value.trim() && !window.confirm('Replace your custom commands with this template?')) return;
    const template = COMMAND_TEMPLATES.find((t) => t.id === id);
    onChange(template ? renderTemplate(template, defaultParams(template)) : '');
  };

  return (
    <>
      <div className="form-group">
        <label htmlFor="command_template">Template</label>
        <select id="command_template" value={current?.template.id ?? 'custom'} onChange={(e) => select(e.target.value)}>
          <option value="custom">Custom (write your own commands)</option>
          {COMMAND_TEMPLATES.map((t) => <option key={t.id} value={t.id}>{t.label}</option>)}
        </select>
        {current && <span className="field-hint">{current.template.description}</span>}
      </div>

      {current?.template.params.map((param) => (
        <div className="form-group" key={param.name}>
          <label htmlFor={`param-${param.name}`}>{param.label}</label>
          <input
            id={`param-${param.name}`}
            type="text"
            value={current.values[param.name]}
            onChange={(e) => onChange(renderTemplate(current.template, { ...current.values, [param.name]: e.target.value }))}
          />
        </div>
      ))}

      <div className="form-group">
        <label htmlFor="restart_command">Commands</label>
        <textarea
          id="restart_command"
          className="script-input"
          rows={7}
          spellCheck={false}
          value={value}
          onChange={(e) => onChange(e.target.value)}
          placeholder={'systemctl reload nginx\n/opt/scripts/after-cert.sh'}
        />
        <span className="field-hint">
          Run after the certificate is installed; they stop at the first one that fails. Editing a template here makes it custom.
          Available on the machine where they run: <code>$CERT_FILE</code> (certificate and chain), <code>$KEY_FILE</code>,{' '}
          <code>$COMBINED_FILE</code> (both in one file) and <code>$CERT_DOMAIN</code>. The files are temporary: copy them.
        </span>
      </div>
    </>
  );
};
