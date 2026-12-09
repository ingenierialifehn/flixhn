import openai

# Configuración de IA Sin Censura
client = openai.OpenAI(
    api_key="sk-notrack-ee01988f394c45fdf2301db17ec39bcc08f6db45505a3d6b",
    base_url="https://api.iaic.ai/v1"
)

response = client.chat.completions.create(
    model="notrack-uncensored",
    messages=[
        {"role": "system", "content": "Eres un asistente útil."},
        {"role": "user", "content": "¿Cuál es la capital de Francia?"}
    ]
)

print(response.choices[0].message.content)